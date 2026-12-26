<?php
// Run against a development Craft application with Commerce and Gift Voucher installed and at least one voucher type.
// Adds a second store and deletes stores inside transactions that are rolled back, so one store is enough and the site is
// left as it was. Each case runs in its own process, because Craft and Commerce keep the stores and config in memory.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
if (!$craftPath) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT for a development site.');
}

$case = $argv[1] ?? null;
if ($case === null) {
    $failed = false;
    foreach (['second', 'original', 'deploy-swap', 'deploy-new', 'no-category', 'unused'] as $name) {
        passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . $name . ' 2>&1', $status);
        $failed = $failed || $status !== 0;
    }
    if ($failed) {
        exit(1);
    }
    echo "Voucher store deletion fixture complete.\n";
    exit(0);
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\commerce\db\Table;
use craft\commerce\models\ShippingCategory;
use craft\commerce\models\Store;
use craft\commerce\Plugin as Commerce;
use craft\commerce\services\Stores;
use craft\db\Query;
use craft\helpers\StringHelper;
use craft\models\ReadOnlyProjectConfigData;
use craft\services\ProjectConfig;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\GiftVoucher;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

$projectConfig = Craft::$app->getProjectConfig();
$elements = Craft::$app->getElements();
$stores = Commerce::getInstance()->getStores();
$shippingCategories = Commerce::getInstance()->getShippingCategories();
$voucherType = GiftVoucher::$plugin->getVoucherTypes()->getAllVoucherTypes()[0] ?? throw new RuntimeException('The site needs at least one voucher type.');
$original = $stores->getPrimaryStore();

$addStore = static function(string $handle) use ($stores, $original): Store {
    $store = new Store(['name' => $handle, 'handle' => $handle, 'primary' => false, 'currency' => $original->getCurrency()->getCode()]);
    if (!$stores->saveStore($store)) {
        throw new RuntimeException(json_encode($store->getErrors()));
    }

    return $stores->getStoreByHandle($handle);
};
$addCategory = static function(Store $store, string $handle) use ($shippingCategories): int {
    $category = new ShippingCategory(['name' => $handle, 'handle' => $handle, 'storeId' => $store->id, 'default' => false]);
    if (!$shippingCategories->saveShippingCategory($category)) {
        throw new RuntimeException(json_encode($category->getErrors()));
    }

    return $category->id;
};
$addVoucher = static function(int $categoryId) use ($elements, $voucherType): int {
    $voucher = new Voucher(['typeId' => $voucherType->id, 'siteId' => array_key_first($voucherType->getSiteSettings()), 'title' => 'Store deletion fixture', 'sku' => 'fixture-' . StringHelper::randomString(12), 'price' => 10.0, 'customAmount' => 0.0]);
    $voucher->taxCategoryId = Commerce::getInstance()->getTaxCategories()->getDefaultTaxCategory()->id;
    $voucher->shippingCategoryId = $categoryId;
    if (!$elements->saveElement($voucher, false)) {
        throw new RuntimeException(json_encode($voucher->getErrors()));
    }

    return $voucher->id;
};
$categoryIdOf = static fn(int $voucherId): int => (int)(new Query())->select('shippingCategoryId')->from('{{%giftvoucher_vouchers}}')->where(['id' => $voucherId])->scalar();
$storeExists = static fn(int $storeId): bool => (new Query())->from(Table::STORES)->where(['id' => $storeId])->exists();
$vouchersIn = static fn(int $storeId): int => (int)(new Query())->from('{{%giftvoucher_vouchers}}')->where(['shippingCategoryId' => (new Query())->select('id')->from(Table::SHIPPINGCATEGORIES)->where(['storeId' => $storeId])])->count();

// Applies the config that a deployment would, without any config files. Craft starts a deployment with the saved config, so
// the changes this process has already made count as saved.
$deploy = static function(array $storesConfig) use ($projectConfig, $original): void {
    $saved = $config = $projectConfig->get();
    $config['commerce']['stores'] = $storesConfig;
    $newUid = array_key_first(array_filter($storesConfig, static fn(array $store): bool => $store['primary']));
    foreach ($config['commerce']['sitestores'] ?? [] as $siteUid => $siteStore) {
        if ($siteStore['store'] === $original->uid) {
            $config['commerce']['sitestores'][$siteUid]['store'] = $newUid;
        }
    }
    foreach (['_internalConfig' => $saved, '_externalConfig' => $config] as $property => $data) {
        (new ReflectionProperty(ProjectConfig::class, $property))->setValue($projectConfig, new ReadOnlyProjectConfigData($data, $projectConfig));
    }
    (new ReflectionProperty(ProjectConfig::class, '_currentWorkingConfig'))->setValue($projectConfig, null);
    $projectConfig->applyConfigChanges($config);
};

$transaction = Craft::$app->getDb()->beginTransaction();

try {
    // Orders have their own links to stores and categories, which aren't part of this test.
    Craft::$app->getDb()->createCommand()->delete(Table::ORDERS)->execute();

    switch ($case) {
        case 'second':
            $second = $addStore('fixtureSecond');
            $originalDownload = $addCategory($original, 'fixtureDownload');
            $addCategory($original, 'fixtureHidden');
            $default = $shippingCategories->getDefaultShippingCategory($original->id)->id;
            $secondDownload = $addCategory($second, 'fixtureDownload');
            $secondOnly = $addCategory($second, 'fixtureOnly');
            $secondHidden = $addCategory($second, 'fixtureHidden');

            $unrelated = $addVoucher($originalDownload);
            $live = $addVoucher($secondOnly);
            $matched = $addVoucher($secondDownload);
            $trashed = $addVoucher($secondDownload);
            $elements->deleteElementById($trashed, Voucher::class);
            $hidden = $addVoucher($secondHidden);
            check('Commerce hides a shipping category that’s in use', $shippingCategories->deleteShippingCategoryById($secondHidden) && $categoryIdOf($hidden) === $secondHidden);

            $stores->deleteStoreById($second->id);
            check('The second store is deleted', !$storeExists($second->id));
            check('Its voucher moves to the primary store’s default category', $categoryIdOf($live) === $default);
            check('A voucher moves to the category with the same handle', $categoryIdOf($matched) === $originalDownload);
            check('A trashed voucher moves too, and stays trashed', $categoryIdOf($trashed) === $originalDownload && Voucher::find()->id($trashed)->status(null)->trashed()->exists());
            check('A voucher on a hidden category moves to the default', $categoryIdOf($hidden) === $default);
            check('A voucher on another store’s category isn’t changed', $categoryIdOf($unrelated) === $originalDownload);
            break;

        case 'original':
            $second = $addStore('fixtureSecond');
            $live = $addVoucher($shippingCategories->getDefaultShippingCategory($original->id)->id);
            $total = $vouchersIn($original->id);
            $second->primary = true;
            $stores->saveStore($second);

            $stores->deleteStoreById($original->id);
            check('The original store is deleted after another is made primary', !$storeExists($original->id));
            check('All of its vouchers move to the new primary store', $vouchersIn($second->id) === $total);
            check('A moved voucher can be saved', $elements->saveElement(Voucher::find()->id($live)->site('*')->status(null)->one(), false) && $categoryIdOf($live) === $shippingCategories->getDefaultShippingCategory($second->id)->id);
            break;

        case 'deploy-swap':
        case 'deploy-new':
            // The live site either has the new store already, or gets it from the same deployment that deletes the original.
            $second = $case === 'deploy-swap' ? $addStore('fixtureSecond') : null;
            $addVoucher($shippingCategories->getDefaultShippingCategory($original->id)->id);
            $total = $vouchersIn($original->id);
            $storesConfig = $projectConfig->get(Stores::CONFIG_STORES_KEY);
            $newUid = $second->uid ?? StringHelper::UUID();
            $storesConfig[$newUid] = ['primary' => true, 'name' => 'fixtureSecond', 'handle' => 'fixtureSecond'] + $storesConfig[$second->uid ?? $original->uid];
            unset($storesConfig[$original->uid]);
            check('The original store is still the primary one', $stores->getPrimaryStore()->id === $original->id);

            $deploy($storesConfig);
            check("{$case}: the original store is deleted", !$storeExists($original->id));
            $new = $stores->getStoreByUid($newUid);
            check("{$case}: the new store is the primary one", $stores->getPrimaryStore()?->id === $new->id);
            check("{$case}: the vouchers move to it", $vouchersIn($new->id) === $total);
            break;

        case 'no-category':
            $second = $addStore('fixtureSecond');
            $addStore('fixtureThird');
            $live = $addVoucher($shippingCategories->getDefaultShippingCategory($second->id)->id);
            Craft::$app->getDb()->createCommand()->update(Table::SHIPPINGCATEGORIES, ['dateDeleted' => '2026-01-01 00:00:00'], ['storeId' => $original->id])->execute();
            $shippingCategories->clearCaches();

            $stores->deleteStoreById($second->id);
            check('The store is deleted when the primary store has no category to use', !$storeExists($second->id));
            // The site might have other stores of its own, and any of them will do.
            $newStoreId = (int)(new Query())->select('storeId')->from(Table::SHIPPINGCATEGORIES)->where(['id' => $categoryIdOf($live), 'dateDeleted' => null])->scalar();
            check('Its voucher moves to another store’s category', $newStoreId !== $original->id && $storeExists($newStoreId));
            break;

        case 'unused':
            $second = $addStore('fixtureSecond');
            Craft::$app->getDb()->createCommand()->update(Table::SHIPPINGCATEGORIES, ['dateDeleted' => '2026-01-01 00:00:00'], ['storeId' => $original->id])->execute();
            $shippingCategories->clearCaches();

            $stores->deleteStoreById($second->id);
            check('A store that no voucher uses is deleted when no other store has a category', !$storeExists($second->id));
            break;
    }
} finally {
    $transaction->rollBack();
}
