<?php
// Run against a development Craft application with Commerce and Gift Voucher installed and a second store. The voucher
// must be on that store's site. Saves it the way the slideout and the edit page would when only something else has been
// changed, and rolls everything back.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
$otherStoreSiteHandle = getenv('GIFT_VOUCHER_TEST_OTHER_STORE_SITE');
if (!$craftPath || !$voucherId || !$otherStoreSiteHandle) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT, GIFT_VOUCHER_TEST_VOUCHER_ID and GIFT_VOUCHER_TEST_OTHER_STORE_SITE for a development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\commerce\Plugin as Commerce;
use craft\web\View;
use verbb\giftvoucher\elements\Voucher;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

// What a browser would send for the category field. Newer Commerce versions use a chip with a hidden input after an empty
// one, and older versions a select menu, which sends its first option when none is selected.
function postedCategoryId(string $html): int
{
    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $xpath = new DOMXPath($document);
    if ($select = $xpath->query('//select[@name="shippingCategoryId"]')->item(0)) {
        $option = $xpath->query('.//option[@selected]', $select)->item(0) ?? $xpath->query('.//option', $select)->item(0);

        return (int)$option?->getAttribute('value');
    }
    $inputs = $xpath->query('//input[starts-with(@name, "shippingCategoryId")]');

    return $inputs->length ? (int)$inputs->item($inputs->length - 1)->getAttribute('value') : 0;
}

$sites = Craft::$app->getSites();
$stores = Commerce::getInstance()->getStores();
$shippingCategories = Commerce::getInstance()->getShippingCategories();
$primaryStore = $stores->getPrimaryStore();
$primarySite = $primaryStore->getSites()->first();
$otherSite = $sites->getSiteByHandle($otherStoreSiteHandle);
$otherStore = $otherSite ? $stores->getStoreBySiteId($otherSite->id) : null;
if (!$otherStore || $otherStore->id === $primaryStore->id) {
    throw new RuntimeException('GIFT_VOUCHER_TEST_OTHER_STORE_SITE must be a site of a store that isn’t the primary one.');
}
$load = static fn(int $siteId): ?Voucher => Voucher::find()->id($voucherId)->siteId($siteId)->status(null)->one();
if (!$load($primarySite->id) || !$load($otherSite->id)) {
    throw new RuntimeException('The voucher must be on both stores’ sites.');
}

$view = Craft::$app->getView();
$view->setTemplateMode(View::TEMPLATE_MODE_CP);
$slideoutField = static fn(Voucher $voucher): string => (new ReflectionMethod($voucher, 'shippingCategoryFieldHtml'))->invoke($voucher, false);
$editPageFields = static fn(Voucher $voucher): string => $view->renderString("{% import 'gift-voucher/vouchers/_fields' as fields %}{{ fields.behavioralMetaFields(voucher) }}", ['voucher' => $voucher], View::TEMPLATE_MODE_CP);
$save = static function(Voucher $voucher, int $categoryId): void {
    $voucher->setAttributesFromRequest(['shippingCategoryId' => (string)$categoryId]);
    if (!Craft::$app->getElements()->saveElement($voucher)) {
        throw new RuntimeException(json_encode($voucher->getErrors()));
    }
};

$primaryCategory = $shippingCategories->getDefaultShippingCategory($primaryStore->id);
$otherCategory = $shippingCategories->getDefaultShippingCategory($otherStore->id);
$originalSite = $sites->getCurrentSite();
$transaction = Craft::$app->getDb()->beginTransaction();
try {
    $save($load($primarySite->id), $primaryCategory->id);
    check('The primary store’s category is saved', $load($primarySite->id)->shippingCategoryId === $primaryCategory->id);

    $voucher = $load($otherSite->id);
    $save($voucher, postedCategoryId($slideoutField($voucher)));
    check('Saving the slideout from the other store keeps the category', $load($primarySite->id)->shippingCategoryId === $primaryCategory->id);

    // The edit page lists the categories of the store the control panel is open on.
    foreach (['the primary store’s domain' => $primarySite, 'the other store’s domain' => $otherSite] as $label => $currentSite) {
        $sites->setCurrentSite($currentSite);
        $voucher = $load($otherSite->id);
        $save($voucher, postedCategoryId($editPageFields($voucher)));
        check("Saving the edit page on {$label} keeps the category", $load($primarySite->id)->shippingCategoryId === $primaryCategory->id);
    }
    $sites->setCurrentSite($originalSite);

    $save($load($otherSite->id), $otherCategory->id);
    check('Staff can still choose one of the other store’s categories', $load($otherSite->id)->shippingCategoryId === $otherCategory->id);

    $voucher = $load($primarySite->id);
    $save($voucher, postedCategoryId($slideoutField($voucher)));
    check('Saving the slideout from the primary store keeps that one too', $load($otherSite->id)->shippingCategoryId === $otherCategory->id);
} finally {
    $sites->setCurrentSite($originalSite);
    $transaction->rollBack();
}

echo "Voucher shipping category save fixture complete.\n";
