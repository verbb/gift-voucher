<?php
// Run against a development Craft application with Commerce and Gift Voucher installed and at least one voucher type.
// The voucher type is changed inside a transaction that is rolled back, so the site is left as it was.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
if (!$craftPath) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT for a development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\db\Query;
use craft\events\ConfigEvent;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\services\VoucherTypes;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

// Dev mode turns PHP warnings into exceptions. Do the same here, so the result doesn't depend on the site's dev mode.
set_error_handler(static function(int $severity, string $message, string $file, int $line): never {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

$voucherTypes = GiftVoucher::$plugin->getVoucherTypes();
$allConfig = Craft::$app->getProjectConfig()->get(VoucherTypes::CONFIG_VOUCHERTYPES_KEY);
if (!is_array($allConfig) || !$allConfig) {
    throw new RuntimeException('The site needs at least one voucher type.');
}
$uid = array_key_first($allConfig);
$storedConfig = $allConfig[$uid];

$readDescriptionFormat = static fn(): mixed => (new Query())
    ->select('descriptionFormat')
    ->from('{{%giftvoucher_vouchertypes}}')
    ->where(['uid' => $uid])
    ->scalar();

$applyConfig = static function(array $config) use ($voucherTypes, $uid): void {
    $voucherTypes->handleChangedVoucherType(new ConfigEvent([
        'path' => VoucherTypes::CONFIG_VOUCHERTYPES_KEY . '.' . $uid,
        'tokenMatches' => [$uid],
        'newValue' => $config,
    ]));
};

$transaction = Craft::$app->getDb()->beginTransaction();

try {
    // Gift Voucher 4.0.10 and earlier (3.0.19 and earlier on Craft 4) wrote voucher type config without this key.
    $oldConfig = $storedConfig;
    unset($oldConfig['descriptionFormat']);
    $applyConfig($oldConfig);
    check('Config without descriptionFormat is applied', true);
    check('Config without descriptionFormat stores no description format', $readDescriptionFormat() === null);

    $newConfig = $storedConfig;
    $newConfig['descriptionFormat'] = '{product.title} fixture';
    $applyConfig($newConfig);
    check('Config with descriptionFormat stores it', $readDescriptionFormat() === '{product.title} fixture');
} finally {
    $transaction->rollBack();
}
