<?php
// Run against a development Craft application with Commerce and Gift Voucher installed and a second store. The voucher
// must be on that store's site. Everything is rolled back.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
$otherStoreSiteHandle = getenv('GIFT_VOUCHER_TEST_OTHER_STORE_SITE');
if (!$craftPath || !$voucherId || !$otherStoreSiteHandle) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT, GIFT_VOUCHER_TEST_VOUCHER_ID and GIFT_VOUCHER_TEST_OTHER_STORE_SITE for a development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\commerce\models\ShippingCategory;
use craft\commerce\Plugin as Commerce;
use verbb\giftvoucher\elements\Voucher;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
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

// Use a category the other store has too, but not as its default, to tell the two apart. The documented Download set-up has one.
$primaryCategory = $shippingCategories->getAllShippingCategories($primaryStore->id)->first(static fn($category): bool => $shippingCategories->getShippingCategoryByHandle($category->handle, $otherStore->id)?->default === false);
if (!$primaryCategory) {
    throw new RuntimeException('Both stores need a shipping category with the same handle that isn’t the other store’s default.');
}
$otherCategory = $shippingCategories->getShippingCategoryByHandle($primaryCategory->handle, $otherStore->id);
$otherDefault = $shippingCategories->getDefaultShippingCategory($otherStore->id);
$originalSite = $sites->getCurrentSite();
$transaction = Craft::$app->getDb()->beginTransaction();
try {
    // A category only the primary store has
    $handle = 'gvPrimaryOnly' . bin2hex(random_bytes(4));
    $primaryOnly = new ShippingCategory(['name' => $handle, 'handle' => $handle, 'storeId' => $primaryStore->id, 'default' => false]);

    if (!$shippingCategories->saveShippingCategory($primaryOnly)) {
        throw new RuntimeException(json_encode($primaryOnly->getErrors()));
    }

    // Control panel requests run on the primary site, even for another store's order.
    foreach (['the primary site' => $primarySite, 'the other store’s site' => $otherSite] as $label => $currentSite) {
        $sites->setCurrentSite($currentSite);

        $voucher = $load($primarySite->id);
        $voucher->shippingCategoryId = $primaryCategory->id;
        check("From {$label}: the primary store gets the chosen category", $voucher->getShippingCategory()->id === $primaryCategory->id);

        $voucher = $load($otherSite->id);
        $voucher->shippingCategoryId = $primaryCategory->id;
        check("From {$label}: the other store gets its own category with the same handle", $voucher->getShippingCategory()->storeId === $otherStore->id && $voucher->getShippingCategory()->id === $otherCategory->id);

        $voucher = $load($otherSite->id);
        $voucher->shippingCategoryId = $primaryOnly->id;
        check("From {$label}: the other store gets its default without a category with that handle", $voucher->getShippingCategory()->id === $otherDefault->id);

        // Staff can save the other store's category from its site.
        $voucher = $load($primarySite->id);
        $voucher->shippingCategoryId = $otherCategory->id;
        check("From {$label}: the primary store gets its own category for one saved from the other store", $voucher->getShippingCategory()->id === $primaryCategory->id);
    }
} finally {
    $transaction->rollBack();
    $sites->setCurrentSite($originalSite);
}

echo "Voucher shipping category store fixture complete.\n";
