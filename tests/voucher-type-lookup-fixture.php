<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
if (!$craftPath) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT for a development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\helpers\StringHelper;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\models\VoucherType;
use verbb\giftvoucher\models\VoucherTypeSite;
use verbb\giftvoucher\services\VoucherTypes;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

$plugin = GiftVoucher::$plugin;
$voucherTypes = $plugin->getVoucherTypes();
$handle = 'gvLookupFixture' . bin2hex(random_bytes(4));

// Code storage stays configurable from the plugin settings. A closure definition can return any class, so it's skipped.
$codeStorage = $plugin->getSettings()->codeStorage;
$codeStorageClass = match (true) {
    is_array($codeStorage) => $codeStorage['class'] ?? $codeStorage['__class'] ?? null,
    $codeStorage instanceof Closure => null,
    is_object($codeStorage) => get_class($codeStorage),
    default => $codeStorage,
};
if ($codeStorageClass) {
    check('Code storage uses the class from the plugin settings', $plugin->getCodeStorage() instanceof $codeStorageClass);
} else {
    echo "Code storage uses the class from the plugin settings: SKIPPED (closure definition)\n";
}

// This script never runs the request that flushes project config, so the voucher type only exists in memory.
// The transaction rolls back the records the project config handlers write.
$transaction = Craft::$app->getDb()->beginTransaction();
try {
    $afterSave = false;
    $voucherTypes->on(VoucherTypes::EVENT_AFTER_SAVE_VOUCHERTYPE, function() use (&$afterSave): void {
        $afterSave = true;
    });

    // A "create it if it's missing" lookup fills the service's memoized voucher types before the save.
    check('The voucher type does not exist before it is saved', $voucherTypes->getVoucherTypeByHandle($handle) === null);

    $voucherType = new VoucherType([
        'name' => 'Lookup fixture ' . $handle,
        'handle' => $handle,
    ]);
    // Saving requires settings for every site, so the fixture also runs on multi-site installs.
    $siteSettings = [];
    foreach (Craft::$app->getSites()->getAllSiteIds() as $siteId) {
        $siteSettings[$siteId] = new VoucherTypeSite([
            'siteId' => $siteId,
            'hasUrls' => false,
        ]);
    }
    $voucherType->setSiteSettings($siteSettings);

    check('The voucher type saves', $voucherTypes->saveVoucherType($voucherType) && $voucherType->id);
    check('The saved voucher type is found by ID in the same request', $voucherTypes->getVoucherTypeById($voucherType->id)?->uid === $voucherType->uid);
    check('The saved voucher type is found by handle in the same request', $voucherTypes->getVoucherTypeByHandle($handle)?->id === $voucherType->id);
    check('A voucher of the saved type resolves its type', (new Voucher(['typeId' => $voucherType->id]))->getType()?->id === $voucherType->id);
    check('Listeners on the service instance see the save', $afterSave);

    check('The voucher type deletes', $voucherTypes->deleteVoucherTypeById($voucherType->id));
    check('The deleted voucher type is gone by ID in the same request', $voucherTypes->getVoucherTypeById($voucherType->id) === null);
    check('The deleted voucher type is gone by handle in the same request', $voucherTypes->getVoucherTypeByHandle($handle) === null);

    // Project config can add a voucher type without a field layout, which the control panel always gives one.
    $config = $voucherType->getConfig();
    unset($config['voucherFieldLayouts']);
    $uid = StringHelper::UUID();
    Craft::$app->getProjectConfig()->set(VoucherTypes::CONFIG_VOUCHERTYPES_KEY . '.' . $uid, $config);
    $voucherType = $voucherTypes->getVoucherTypeByHandle($handle);
    check('A voucher type from project config without a field layout is added', $voucherType?->uid === $uid && !$voucherType->fieldLayoutId);
    check('It deletes', $voucherTypes->deleteVoucherTypeById($voucherType->id) && $voucherTypes->getVoucherTypeByHandle($handle) === null);
} finally {
    $transaction->rollBack();
}
