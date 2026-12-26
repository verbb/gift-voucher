<?php
// Run against a development Craft application with Commerce and Gift Voucher installed and more than one site, where a
// voucher type is enabled for only some sites (for example after applying project config that lists fewer sites for the
// type). The site the type isn't enabled for must share a store with one it is. A site in another store that the type
// isn't enabled for either is optional.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherTypeHandle = getenv('GIFT_VOUCHER_TEST_VOUCHER_TYPE');
$unsupportedSiteHandle = getenv('GIFT_VOUCHER_TEST_UNSUPPORTED_SITE');
$otherStoreSiteHandle = getenv('GIFT_VOUCHER_TEST_OTHER_STORE_SITE');
if (!$craftPath || !$voucherTypeHandle || !$unsupportedSiteHandle) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT, GIFT_VOUCHER_TEST_VOUCHER_TYPE and GIFT_VOUCHER_TEST_UNSUPPORTED_SITE for a development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\Site;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\adjusters\GiftVoucherAdjuster;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\storage\Session;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

$sites = Craft::$app->getSites();
$elements = Craft::$app->getElements();
$commerce = Commerce::getInstance();
$stores = $commerce->getStores();
$voucherType = GiftVoucher::$plugin->getVoucherTypes()->getVoucherTypeByHandle($voucherTypeHandle);
$unsupportedSite = $sites->getSiteByHandle($unsupportedSiteHandle);
$otherStoreSite = $otherStoreSiteHandle ? $sites->getSiteByHandle($otherStoreSiteHandle) : null;
if (!$voucherType || !$unsupportedSite) {
    throw new RuntimeException('The voucher type or site was not found.');
}
$typeSiteIds = array_keys($voucherType->getSiteSettings());
$store = $stores->getStoreBySiteId($unsupportedSite->id);
$supportedSite = null;
foreach ($typeSiteIds as $siteId) {
    if ($stores->getStoreBySiteId($siteId)->id === $store->id) {
        $supportedSite = $sites->getSiteById($siteId);
        break;
    }
}
if (!$supportedSite || in_array($unsupportedSite->id, $typeSiteIds)) {
    throw new RuntimeException('The voucher type must be enabled for another site of the same store, but not for the given one.');
}
if ($otherStoreSite && ($stores->getStoreBySiteId($otherStoreSite->id)->id === $store->id || in_array($otherStoreSite->id, $typeSiteIds))) {
    throw new RuntimeException('GIFT_VOUCHER_TEST_OTHER_STORE_SITE must be in another store, and the voucher type must not be enabled for it.');
}

$storage = new class extends Session {
    public array $keys = [];

    public function getCodeKeys(Order $order): array
    {
        return $this->keys;
    }
};
GiftVoucher::$plugin->set('codeStorage', $storage);

$originalSite = $sites->getCurrentSite();
$transaction = Craft::$app->getDb()->beginTransaction();
try {
    // A new voucher only gets the sites its type has now, unlike one saved before the type lost a site.
    $voucher = new Voucher([
        'typeId' => $voucherType->id,
        'siteId' => $supportedSite->id,
        'title' => 'Voucher code site fixture',
        'sku' => 'CODE-SITE-' . bin2hex(random_bytes(6)),
        'price' => 50,
        'enabled' => true,
        'taxCategoryId' => $commerce->getTaxCategories()->getDefaultTaxCategory()->id,
        'shippingCategoryId' => $commerce->getShippingCategories()->getDefaultShippingCategory($store->id)->id,
    ]);
    if (!$elements->saveElement($voucher)) {
        throw new RuntimeException(json_encode($voucher->getErrors()));
    }
    $code = new Code([
        'voucherId' => $voucher->id,
        'codeKey' => 'CODE-SITE-' . bin2hex(random_bytes(6)),
        'originalAmount' => 50,
        'currentAmount' => 50,
        'enabled' => true,
    ]);
    if (!$elements->saveElement($code)) {
        throw new RuntimeException(json_encode($code->getErrors()));
    }
    $storage->keys = [$code->codeKey];
    check('The voucher isn’t on the unsupported site', !Voucher::find()->id($voucher->id)->siteId($unsupportedSite->id)->status(null)->exists());

    $matches = static function(?Order $order = null) use ($code): bool {
        $error = '';

        return GiftVoucher::$plugin->getCodes()->matchCode($code->codeKey, $error, $order) && $error === '';
    };
    $newOrder = static fn(Site $site): Order => new Order([
        'number' => bin2hex(random_bytes(16)),
        'storeId' => $stores->getStoreBySiteId($site->id)->id,
        'orderSiteId' => $site->id,
    ]);
    // An unsaved, empty cart still gets a (zero) voucher adjustment when the code applies.
    $adjustments = static fn(Order $order): array => (new GiftVoucherAdjuster())->adjust($order);
    $loadVoucher = static fn(): ?Voucher => Code::find()->id($code->id)->one()->getVoucher();

    $sites->setCurrentSite($supportedSite);
    check('Supported site: the code is accepted', $matches() && $matches($newOrder($supportedSite)));
    check('Supported site: the code applies', count($adjustments($newOrder($supportedSite))) === 1);
    check('Supported site: the voucher comes from the current site', $loadVoucher()?->siteId === $supportedSite->id);

    $sites->setCurrentSite($unsupportedSite);
    check('Other site of the store: the code is accepted', $matches() && $matches($newOrder($unsupportedSite)));
    $adjustment = $adjustments($newOrder($unsupportedSite))[0] ?? null;
    check('Other site of the store: the code applies with the voucher’s title', $adjustment?->name === $voucher->title);
    check('Other site of the store: the voucher comes from a site that has it', in_array($loadVoucher()?->siteId, $typeSiteIds));

    // Give another store's site a copy of the voucher that's older than any other. Vouchers can't be saved there, as the
    // type isn't enabled for it.
    if ($otherStoreSite) {
        $columns = (new Query())->from(Table::ELEMENTS_SITES)->where(['elementId' => $voucher->id, 'siteId' => $supportedSite->id])->one();
        // MySQL replaces an ID of 0 with the next one, so go below it.
        $id = min((int)(new Query())->from(Table::ELEMENTS_SITES)->min('id'), 0) - 1;
        Craft::$app->getDb()->createCommand()->insert(Table::ELEMENTS_SITES, ['id' => $id, 'content' => null, 'siteId' => $otherStoreSite->id, 'uid' => StringHelper::UUID(), 'title' => 'Other store'] + $columns)->execute();
        check('Other site of the store: the voucher comes from the same store, not the oldest copy', $loadVoucher()?->title === $voucher->title);

        // Code storage is cleared once an order completes, so the voucher comes from the order's reservations.
        $storage->keys = [];
        $completedOrder = $newOrder($unsupportedSite);
        $completedOrder->isCompleted = true;
        Db::insert('{{%giftvoucher_reservations}}', ['codeId' => $code->id, 'orderNumber' => $completedOrder->number, 'amount' => 50, 'status' => 'spent']);
        $completedName = static fn(): ?string => $adjustments($completedOrder)[0]->name ?? null;
        check('Completed order: the discount keeps its name from the order’s store', $completedName() === $voucher->title);
        $completedOrder->orderSiteId = (int)(new Query())->from(Table::SITES)->max('id') + 1000;
        check('Completed order from a deleted site: the discount still uses the order’s store', $completedName() === $voucher->title);
        $storage->keys = [$code->codeKey];

        Craft::$app->getDb()->createCommand()->delete(Table::ELEMENTS_SITES, ['elementId' => $voucher->id, 'siteId' => $otherStoreSite->id])->execute();
    }

    if ($otherStoreSite) {
        $otherStore = $stores->getStoreBySiteId($otherStoreSite->id);
        $sites->setCurrentSite($otherStoreSite);

        // A type can be enabled for the other store through a different site, in which case its codes work there.
        $expected = (bool)array_filter($typeSiteIds, fn(int $siteId): bool => $stores->getStoreBySiteId($siteId)->id === $otherStore->id);
        check('Other store: the code only works when its voucher type is in that store', $matches() === $expected && $matches($newOrder($otherStoreSite)) === $expected);
        check('Other store: the adjuster agrees', (count($adjustments($newOrder($otherStoreSite))) === 1) === $expected);
    }

    $sites->setCurrentSite($unsupportedSite);
    check('The voucher soft-deletes', $elements->deleteElement($voucher));
    check('A trashed voucher’s code is still refused on every site', !$matches() && $adjustments($newOrder($unsupportedSite)) === [] && $loadVoucher() === null);
} finally {
    $transaction->rollBack();
    $sites->setCurrentSite($originalSite);
}

echo "Voucher code site fixture complete.\n";
