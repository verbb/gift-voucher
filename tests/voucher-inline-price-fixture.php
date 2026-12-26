<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');

if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\db\Query;
use craft\helpers\App;
use verbb\giftvoucher\elements\Voucher;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }

    echo $name . ": PASS\n";
}

function loadVoucher(int $id): Voucher
{
    return Voucher::find()->id($id)->status(null)->one() ?? throw new RuntimeException('GIFT_VOUCHER_TEST_VOUCHER_ID must be an existing voucher.');
}

$elements = Craft::$app->getElements();
// Older Craft only sets up a folder for the price field's published files in web requests.
Craft::$app->getView()->setAssetManager(Craft::createObject(App::assetManagerConfig()));
$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $voucher = loadVoucher($voucherId);
    $voucher->customAmount = null;
    $voucher->price = 1234.5;
    $expected = Craft::$app->getFormattingLocale()->getFormatter()->asDecimal(1234.5);
    $html = $voucher->getInlineAttributeInputHtml('price');
    check('The Price input edits the voucher price', str_contains($html, 'name="price[value]"') && !str_contains($html, 'basePrice'));
    check('The Price input shows the voucher price', str_contains($html, 'value="' . $expected . '"'));
    check('The SKU input shows the voucher SKU', str_contains($voucher->getInlineAttributeInputHtml('sku'), 'name="sku"'));

    $amounts = [
        ['en-US', '1,234.50', 1234.5],
        ['de-DE', '1.234,50', 1234.5],
        ['fr-FR', '75,25', 75.25],
        ['en-US', '0', 0.0],
    ];

    // Craft's index calls `setAttributes()` before 5.9 and `setAttributesFromRequest()` from then on, so both have to work on every version
    foreach (['setAttributes' => 75.0, 'setAttributesFromRequest' => 80.0] as $method => $newPrice) {
        $voucher = loadVoucher($voucherId);
        $voucher->customAmount = null;

        foreach ($amounts as [$locale, $value, $price]) {
            $voucher->price = 1.0;
            $voucher->$method(['price' => ['locale' => $locale, 'value' => $value]]);
            check("{$method}(): {$value} in {$locale} is read as {$price}", $voucher->price === $price);
            check("{$method}(): {$value} in {$locale} is valid", $voucher->validate(['price']));
        }

        foreach (['', 'abc'] as $value) {
            $voucher->price = 1.0;
            $voucher->$method(['price' => ['locale' => 'en-US', 'value' => $value]]);
            check("{$method}(): a price of \"{$value}\" is reported on the Price column", !$voucher->validate(['price']) && $voucher->hasErrors('price'));
        }

        // Imports and custom code set a plain amount
        foreach ([42.5, '42.5'] as $value) {
            $voucher->price = 1.0;
            $voucher->$method(['price' => $value]);
            check("{$method}(): a plain " . gettype($value) . ' is still set as it is', $voucher->price === 42.5);
        }

        $voucher->$method(['sku' => $voucher->sku]);
        check("{$method}(): the price stays when it isn't given", $voucher->price === 42.5);

        // Saving a new price
        $voucher = loadVoucher($voucherId);
        $voucher->customAmount = null;
        $voucher->$method(['sku' => $voucher->sku, 'price' => ['locale' => 'en-US', 'value' => (string)$newPrice]]);
        check("{$method}(): the voucher saves", $elements->saveElement($voucher));

        $stored = (new Query())->select(['price'])->from('{{%giftvoucher_vouchers}}')->where(['id' => $voucherId])->scalar();
        check("{$method}(): the new price is stored", (float)$stored === $newPrice);
        check("{$method}(): customers are charged the new price", loadVoucher($voucherId)->getPrice() === $newPrice);
    }

    // Imports can set attributes without checking that they're safe
    $voucher->setAttributes(['price' => 42.5], false);
    check('A plain amount is set without the safe attribute check', $voucher->price === 42.5);

    // A custom amount voucher has no price of its own to edit
    $voucher = loadVoucher($voucherId);
    $voucher->customAmount = 1;
    $voucher->price = 0;
    check('A custom amount voucher has no Price input', $voucher->getInlineAttributeInputHtml('price') === $voucher->getAttributeHtml('price'));

    foreach (['setAttributes', 'setAttributesFromRequest'] as $method) {
        $voucher->$method(['price' => ['locale' => 'en-US', 'value' => '75.00']]);
        check("{$method}(): a custom amount voucher keeps a price of 0", $voucher->price === 0.0 && $voucher->validate(['price']));
    }
} finally {
    $transaction->rollBack();
}
