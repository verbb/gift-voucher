<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
$purchasableId = (int)getenv('GIFT_VOUCHER_TEST_PURCHASABLE_ID');

if (!$craftPath || !$voucherId || !$purchasableId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT, GIFT_VOUCHER_TEST_VOUCHER_ID and GIFT_VOUCHER_TEST_PURCHASABLE_ID for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\base\ElementInterface;
use craft\db\Query;
use craft\elements\actions\Restore;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\Voucher;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }

    echo $name . ": PASS\n";
}

function offersRestore(string $elementType): bool
{
    foreach ($elementType::actions('*') as $action) {
        if ($action instanceof Restore) {
            return true;
        }
    }

    return false;
}

function saveOrFail(ElementInterface $element): void
{
    if (!Craft::$app->getElements()->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
}

function purchasableSku(int $id): string|false
{
    return (new Query())->select(['sku'])->from('{{%commerce_purchasables}}')->where(['id' => $id])->scalar();
}

$elements = Craft::$app->getElements();
$codes = GiftVoucher::$plugin->getCodes();

check('The Vouchers index has a Restore action', offersRestore(Voucher::class));
check('The Voucher Codes index has a Restore action', offersRestore(Code::class));

$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $source = Voucher::find()->id($voucherId)->status(null)->one();
    check('The test voucher exists', $source !== null);

    $suffix = bin2hex(random_bytes(4));

    $voucher = new Voucher([
        'typeId' => $source->typeId,
        'siteId' => $source->siteId,
        'taxCategoryId' => $source->taxCategoryId,
        'shippingCategoryId' => $source->shippingCategoryId,
        'title' => 'Restore test ' . $suffix,
        'slug' => 'restore-test-' . $suffix,
        'sku' => 'RESTORE-' . $suffix,
        'price' => 40,
        'enabled' => true,
    ]);
    saveOrFail($voucher);

    $code = new Code([
        'voucherId' => $voucher->id,
        'codeKey' => 'RESTORE-' . $suffix,
        'originalAmount' => 40,
        'currentAmount' => 25,
        'enabled' => true,
    ]);
    saveOrFail($code);

    $siteIds = (new Query())->select(['siteId'])->from('{{%elements_sites}}')->where(['elementId' => $voucher->id])->orderBy(['siteId' => SORT_ASC])->column();
    $url = Voucher::find()->id($voucher->id)->siteId($voucher->siteId)->status(null)->one()->uri;

    // Restore a voucher whose SKU is still free
    check('The voucher goes to the trash', $elements->deleteElement($voucher));

    $trashed = Voucher::find()->id($voucher->id)->siteId($voucher->siteId)->status(null)->trashed()->one();
    check('The voucher restores', $elements->restoreElement($trashed));

    $restored = Voucher::find()->id($voucher->id)->siteId($voucher->siteId)->status(null)->one();
    check('The restored voucher keeps its price, SKU and URI', $restored && $restored->getPrice() === 40.0 && $restored->sku === $voucher->sku && $restored->uri === $url);
    check('The restored voucher can be bought', $restored->getIsAvailable());
    check('The restored voucher still has its Commerce row', purchasableSku($voucher->id) === $voucher->sku);
    check('The restored voucher still has its Commerce store row', (new Query())->from('{{%commerce_purchasables_stores}}')->where(['purchasableId' => $voucher->id, 'storeId' => $restored->getStoreId()])->exists());

    $restoredSiteIds = (new Query())->select(['siteId'])->from('{{%elements_sites}}')->where(['elementId' => $voucher->id])->orderBy(['siteId' => SORT_ASC])->column();
    check('The restored voucher is in the same sites', $siteIds === $restoredSiteIds);

    $error = '';
    check('Its code is accepted again', $codes->matchCode($code->codeKey, $error) && $error === '');
    check('Its code keeps its balance', (float)Code::find()->id($code->id)->status(null)->one()->currentAmount === 25.0);

    // Restore from a site other than the primary one. Commerce only stores the description from the primary site.
    $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;
    $siteIds = array_map('intval', $siteIds);
    $otherSiteIds = array_values(array_diff($siteIds, [$primarySiteId]));

    if ($otherSiteIds && in_array($primarySiteId, $siteIds, true)) {
        check('The voucher goes to the trash from another site', $elements->deleteElement(Voucher::find()->id($voucher->id)->siteId($otherSiteIds[0])->status(null)->one()));

        $trashed = Voucher::find()->id($voucher->id)->siteId($otherSiteIds[0])->status(null)->trashed()->one();
        check('The voucher restores from another site', $elements->restoreElement($trashed));

        $restored = Voucher::find()->id($voucher->id)->siteId($primarySiteId)->status(null)->one();
        $description = (new Query())->select(['description'])->from('{{%commerce_purchasables}}')->where(['id' => $voucher->id])->scalar();
        check('Commerce has the description of a voucher restored from another site', $description !== '' && $description === $restored->getDescription());
    } else {
        echo "Restoring from another site: SKIPPED, as the test voucher's type needs the primary site and one more\n";
    }

    // Restore two vouchers that share a SKU in one go. The first one's SKU is free to use again once it's in the trash, and
    // which of them keeps it doesn't matter.
    $shared = [];

    foreach ([1, 2] as $number) {
        $sharedVoucher = new Voucher([
            'typeId' => $source->typeId,
            'siteId' => $source->siteId,
            'taxCategoryId' => $source->taxCategoryId,
            'shippingCategoryId' => $source->shippingCategoryId,
            'title' => "Shared SKU test {$number} {$suffix}",
            'slug' => "shared-sku-test-{$number}-{$suffix}",
            'sku' => 'SHARED-' . $suffix,
            'price' => 40,
            'enabled' => true,
        ]);
        saveOrFail($sharedVoucher);
        check("Voucher {$number} with a shared SKU goes to the trash", $elements->deleteElement($sharedVoucher));

        $shared[] = Voucher::find()->id($sharedVoucher->id)->siteId($sharedVoucher->siteId)->status(null)->trashed()->one();
    }

    check('Two vouchers that share a SKU restore together', $elements->restoreElements($shared));
    $sharedSkus = [purchasableSku($shared[0]->id), purchasableSku($shared[1]->id)];
    sort($sharedSkus);
    check('One of them keeps the SKU and the other gets its own', $sharedSkus === ['SHARED-' . $suffix, 'SHARED-' . $suffix . '-1']);

    // Restore a voucher whose SKU was taken while it was in the trash
    check('The voucher goes to the trash again', $elements->deleteElement($restored));
    Craft::$app->getDb()->createCommand()->update('{{%commerce_purchasables}}', ['sku' => strtolower($voucher->sku)], ['id' => $purchasableId])->execute();

    $trashed = Voucher::find()->id($voucher->id)->siteId($voucher->siteId)->status(null)->trashed()->one();
    check('The voucher restores when its SKU was taken', $elements->restoreElement($trashed));

    $restored = Voucher::find()->id($voucher->id)->siteId($voucher->siteId)->status(null)->one();
    check('The restored voucher gets its own SKU', $restored->sku === $voucher->sku . '-1' && purchasableSku($voucher->id) === $restored->sku);

    // Restore a code
    check('The code goes to the trash', $elements->deleteElement(Code::find()->id($code->id)->status(null)->one()));
    check('A trashed code is refused', !$codes->matchCode($code->codeKey, $error));
    check('The code restores', $elements->restoreElement(Code::find()->id($code->id)->status(null)->trashed()->one()));
    check('The restored code is accepted', $codes->matchCode($code->codeKey, $error));

    // Restore a code whose voucher is gone
    check('The code goes to the trash again', $elements->deleteElement(Code::find()->id($code->id)->status(null)->one()));
    check('The voucher deletes permanently', $elements->deleteElement($restored, true));

    $trashedCode = Code::find()->id($code->id)->status(null)->trashed()->one();
    check('The trashed code has no voucher', $trashedCode && $trashedCode->voucherId === null);
    check('A code without a voucher restores', $elements->restoreElement($trashedCode));

    $restoredCode = Code::find()->id($code->id)->status(null)->one();
    check('A restored code without a voucher is still refused', $restoredCode && !$codes->matchCode($code->codeKey, $error));
    check('A code that isn\'t in the trash still needs a voucher', !$restoredCode->validate(['voucherId']));

    $restoredCode->voucherId = $voucherId;
    check('The restored code can be given another voucher', $elements->saveElement($restoredCode));
} finally {
    $transaction->rollBack();
}
