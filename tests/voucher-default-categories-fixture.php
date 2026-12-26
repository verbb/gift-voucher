<?php
// Run against a development Craft application with Commerce and Gift Voucher installed, and a voucher type on the primary
// site. Checks which tax and shipping category the edit page would send for new, saved and refused vouchers when a store's
// defaults aren't its first categories. It adds its own categories, tax rate, second site and second store, and everything
// is rolled back, so one site and one store are enough.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');

if (!$craftPath) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\base\ElementInterface;
use craft\commerce\db\Table;
use craft\commerce\elements\Order;
use craft\commerce\models\ShippingCategory;
use craft\commerce\models\SiteStore;
use craft\commerce\models\Store;
use craft\commerce\models\TaxCategory;
use craft\commerce\models\TaxRate;
use craft\commerce\Plugin as Commerce;
use craft\db\Query;
use craft\helpers\Db;
use craft\models\Site;
use craft\web\Request;
use craft\web\View;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\helpers\VoucherHelper;

// Keep going after a failure, so every case that's wrong is listed.
$failed = [];
$check = static function(string $name, bool $condition) use (&$failed): void {
    echo $name . ($condition ? ": PASS\n" : ": FAIL\n");

    if (!$condition) {
        $failed[] = $name;
    }
};

function saved(bool $success, object $model): void
{
    if (!$success) {
        throw new RuntimeException($model::class . ' ' . json_encode($model->getErrors()));
    }
}

$commerce = Commerce::getInstance();
$elements = Craft::$app->getElements();
$sites = Craft::$app->getSites();
$stores = $commerce->getStores();
$taxCategories = $commerce->getTaxCategories();
$shippingCategories = $commerce->getShippingCategories();
$view = Craft::$app->getView();
$consoleRequest = Craft::$app->getRequest();
$originalSite = $sites->getCurrentSite();
$primarySite = $sites->getPrimarySite();
$store = $stores->getStoreBySiteId($primarySite->id);
$suffix = bin2hex(random_bytes(4));

$voucherType = null;

foreach (GiftVoucher::$plugin->getVoucherTypes()->getAllVoucherTypes() as $type) {
    if (isset($type->getSiteSettings()[$primarySite->id])) {
        $voucherType = $type;

        break;
    }
}

if (!$voucherType) {
    throw new RuntimeException('A voucher type must be enabled for the primary site.');
}

// Commerce doesn't sort its categories, and PostgreSQL lists the last one written at the end. Saving a new default also writes the
// others, so the new one is written again to keep it last.
$addTaxCategory = static function(string $name, bool $default) use ($taxCategories, $suffix): int {
    $category = new TaxCategory(['name' => $name, 'handle' => $name . $suffix, 'default' => $default]);
    saved($taxCategories->saveTaxCategory($category), $category);
    Db::update(Table::TAXCATEGORIES, ['default' => $default], ['id' => $category->id]);

    return $category->id;
};
$addShippingCategory = static function(string $name, Store $store, bool $default) use ($shippingCategories, $suffix): int {
    $category = new ShippingCategory(['name' => $name, 'handle' => $name . $suffix, 'storeId' => $store->id, 'default' => $default]);
    saved($shippingCategories->saveShippingCategory($category), $category);
    Db::update(Table::SHIPPINGCATEGORIES, ['default' => $default], ['id' => $category->id]);

    return $category->id;
};
$newVoucher = static fn(array $attributes = []): Voucher => new Voucher($attributes + ['typeId' => $voucherType->id, 'siteId' => $primarySite->id, 'enabled' => true]);

// The tax and shipping categories a browser would send from the edit page, which are the first options when none is selected
$sent = static function(Voucher $voucher) use ($view): array {
    $html = $view->renderString("{% import 'gift-voucher/vouchers/_fields' as fields %}{{ fields.behavioralMetaFields(voucher) }}", ['voucher' => $voucher], View::TEMPLATE_MODE_CP);
    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $xpath = new DOMXPath($document);

    return array_map(static function(string $name) use ($xpath): int {
        $select = $xpath->query("//select[@name=\"$name\"]")->item(0) ?? throw new RuntimeException("The form has no $name menu.");
        $option = $xpath->query('.//option[@selected]', $select)->item(0) ?? $xpath->query('.//option', $select)->item(0);

        return (int)$option?->getAttribute('value');
    }, ['taxCategoryId', 'shippingCategoryId']);
};

// Fills in a voucher from the edit page's form, the way the save action does
$post = static function(Voucher $voucher, array $categories, string $sku) use ($consoleRequest): Voucher {
    $request = new Request();
    $request->setBodyParams([
        'title' => $sku,
        'slug' => strtolower($sku),
        'sku' => $sku,
        'price' => '100',
        'enabled' => '1',
        'customAmount' => '',
        'promotable' => '1',
        'availableForPurchase' => '1',
        'taxCategoryId' => (string)$categories[0],
        'shippingCategoryId' => (string)$categories[1],
    ]);

    // Custom field values are read from the app's own request
    Craft::$app->set('request', $request);

    try {
        return VoucherHelper::populateVoucherFromPost($voucher, $request);
    } finally {
        Craft::$app->set('request', $consoleRequest);
    }
};
$stored = static fn(int $id): array => array_map('intval', array_values((new Query())->select(['taxCategoryId', 'shippingCategoryId'])->from('{{%giftvoucher_vouchers}}')->where(['id' => $id])->one()));
$load = static fn(int $id): ElementInterface => Voucher::find()->id($id)->siteId($primarySite->id)->status(null)->one();

$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $sites->setCurrentSite($primarySite);

    // Staff's own choice, and the store's defaults, are added after the categories that are already there.
    $chosen = [$addTaxCategory('fixtureChosen', false), $addShippingCategory('fixtureChosen', $store, false)];
    $defaults = [$addTaxCategory('fixtureDefault', true), $addShippingCategory('fixtureDefault', $store, true)];
    $first = [array_values($taxCategories->getAllTaxCategories())[0]->id, $shippingCategories->getAllShippingCategories($store->id)->first()->id];

    if (array_intersect_assoc($first, $defaults)) {
        throw new RuntimeException('The new default categories should be listed after the existing ones.');
    }

    // A new voucher
    $voucher = $newVoucher();
    $check('A new voucher starts with the default tax and shipping categories', $sent($voucher) === $defaults);

    $voucher = $post($voucher, $sent($voucher), 'DEFAULTS-' . $suffix);
    saved($elements->saveElement($voucher), $voucher);
    $check('It’s saved with them', $stored($voucher->id) === $defaults);

    $taxRate = new TaxRate(['storeId' => $store->id, 'name' => 'Fixture VAT', 'rate' => 0.2, 'include' => false, 'taxable' => 'price', 'taxCategoryId' => $defaults[0]]);
    saved($commerce->getTaxRates()->saveTaxRate($taxRate), $taxRate);
    $order = new Order(['number' => bin2hex(random_bytes(16)), 'storeId' => $store->id, 'orderSiteId' => $primarySite->id, 'email' => 'default-categories@example.test', 'suppressEmails' => true]);
    saved($elements->saveElement($order), $order);
    $order->addLineItem($commerce->getLineItems()->create($order, ['purchasableId' => $voucher->id, 'qty' => 1]));
    saved($elements->saveElement($order), $order);
    $tax = array_filter($order->getAdjustmentsByType('tax'), static fn($adjustment): bool => $adjustment->name === 'Fixture VAT');
    $check('An order for it is charged the default category’s tax', count($tax) === 1 && round((float)reset($tax)->amount, 2) === 20.0);

    // A refused save shows the form again
    foreach (['the defaults' => $defaults, 'the categories staff chose' => $chosen, 'the first categories, when staff chose them' => $first] as $label => $categories) {
        $voucher = $post($newVoucher(), $categories, 'REFUSED-' . $suffix);
        $voucher->title = '';
        $check("A refused new voucher keeps {$label}", !$elements->saveElement($voucher) && $sent($voucher) === $categories);
    }

    // Saved vouchers
    foreach (['the first categories' => $first, 'other categories' => $chosen] as $label => $categories) {
        $voucher = $newVoucher(['title' => 'Saved', 'sku' => bin2hex(random_bytes(8)), 'price' => 100.0, 'customAmount' => 0.0, 'taxCategoryId' => $categories[0], 'shippingCategoryId' => $categories[1]]);
        saved($elements->saveElement($voucher), $voucher);
        $check("A voucher saved with {$label} keeps them", $sent($load($voucher->id)) === $categories);
    }

    // The last voucher's categories are deleted, so its orders already use the defaults.
    saved($taxCategories->deleteTaxCategoryById($chosen[0]) && $shippingCategories->deleteShippingCategoryById($chosen[1]), $voucher);
    $voucher = $load($voucher->id);
    $check('A voucher whose categories were deleted shows the defaults', $sent($voucher) === $defaults);
    $voucher = $post($voucher, $sent($voucher), 'DELETED-' . $suffix);
    saved($elements->saveElement($voucher), $voucher);
    $check('Saving it saves the defaults', $stored($voucher->id) === $defaults);

    // A second store with its own default, which isn't its first category either
    $secondSite = new Site(['groupId' => $primarySite->groupId, 'name' => 'Fixture', 'handle' => 'fixture' . $suffix, 'language' => $primarySite->language, 'hasUrls' => false, 'primary' => false, 'enabled' => true]);
    saved($sites->saveSite($secondSite), $secondSite);
    $secondStore = new Store(['name' => 'Fixture', 'handle' => 'fixture' . $suffix, 'primary' => false, 'currency' => $store->getCurrency()->getCode()]);
    saved($stores->saveStore($secondStore), $secondStore);
    $secondStore = $stores->getStoreByHandle($secondStore->handle);
    $siteStore = $stores->getAllSiteStores()->firstWhere('siteId', $secondSite->id) ?? new SiteStore(['siteId' => $secondSite->id]);
    $siteStore->storeId = $secondStore->id;
    saved($stores->saveSiteStore($siteStore), $siteStore);
    $secondFirst = $shippingCategories->getAllShippingCategories($secondStore->id)->first()->id;
    $secondDefault = $addShippingCategory('fixtureSecond', $secondStore, true);

    if ($secondFirst === $secondDefault || $stores->getStoreBySiteId($secondSite->id)->id !== $secondStore->id) {
        throw new RuntimeException('The second store wasn’t set up.');
    }

    // The menu lists the categories of the store the control panel is open on, whichever site the voucher is for.
    $check('A new voucher on the second store’s site starts with the defaults of the store that’s listed', $sent($newVoucher(['siteId' => $secondSite->id])) === $defaults);
    $sites->setCurrentSite($secondSite);
    $check('With the control panel on the second store’s domain, it starts with that store’s default', $sent($newVoucher(['siteId' => $secondSite->id])) === [$defaults[0], $secondDefault]);
    $check('A voucher on another of that store’s categories keeps it', $sent($newVoucher(['siteId' => $secondSite->id, 'taxCategoryId' => $first[0], 'shippingCategoryId' => $secondFirst])) === [$first[0], $secondFirst]);
} finally {
    $sites->setCurrentSite($originalSite);
    $transaction->rollBack();
}

if ($failed) {
    throw new RuntimeException(count($failed) . ' failed: ' . implode(', ', $failed));
}

echo "Voucher default categories fixture complete.\n";
