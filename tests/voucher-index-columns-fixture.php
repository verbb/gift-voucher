<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Read-only.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\commerce\Plugin as Commerce;
use verbb\giftvoucher\elements\Voucher;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

$voucher = Voucher::find()->id($voucherId)->status(null)->one();
if (!$voucher) {
    throw new RuntimeException('GIFT_VOUCHER_TEST_VOUCHER_ID must be an existing voucher.');
}

// Every column the Vouchers index offers must render, or ticking it breaks the index.
foreach (array_keys(Voucher::tableAttributes()) as $attribute) {
    try {
        $voucher->getAttributeHtml($attribute);
        $rendered = true;
    } catch (Throwable $e) {
        echo $attribute . ': ' . $e->getMessage() . "\n";
        $rendered = false;
    }
    check("The {$attribute} column renders", $rendered);
}

$iso = Commerce::getInstance()->getPaymentCurrencies()->getPrimaryPaymentCurrencyIso();
$expected = Craft::$app->getLocale()->getFormatter()->asCurrency($voucher->price, strtoupper($iso));
check('The Price column shows the voucher price', $voucher->getAttributeHtml('price') === $expected);
