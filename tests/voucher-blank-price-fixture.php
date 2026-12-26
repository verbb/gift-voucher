<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// Checks that a voucher form with a blank price is refused, and that a price of 0 and a blank custom amount price still save.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');

if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\db\Query;
use craft\web\Request;
use craft\web\View;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\helpers\VoucherHelper;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }

    echo $name . ": PASS\n";
}

function storedPrice(int $id): float
{
    return (float)(new Query())->select(['price'])->from('{{%giftvoucher_vouchers}}')->where(['id' => $id])->scalar();
}

$source = Voucher::find()->id($voucherId)->status(null)->one();

if (!$source) {
    throw new RuntimeException('GIFT_VOUCHER_TEST_VOUCHER_ID must be an existing voucher.');
}

$elements = Craft::$app->getElements();
$view = Craft::$app->getView();
$consoleRequest = Craft::$app->getRequest();
$originalLocale = Craft::$app->getFormattingLocale();
$suffix = bin2hex(random_bytes(4));

// Fill a voucher from a posted form, the way the save action does. Leave `price` out of the params to post no price at all.
$populate = static function(Voucher $voucher, array $params) use ($source, $suffix, $consoleRequest): Voucher {
    $request = new Request();
    $request->setBodyParams($params + [
        'title' => 'Blank price ' . $suffix,
        'slug' => 'blank-price-' . $suffix,
        'sku' => 'BLANK-PRICE-' . $suffix,
        'enabled' => '1',
        'customAmount' => '',
        'promotable' => '1',
        'availableForPurchase' => '1',
        'taxCategoryId' => $source->taxCategoryId,
        'shippingCategoryId' => $source->shippingCategoryId,
    ]);

    // Custom field values are read from the app's own request
    Craft::$app->set('request', $request);

    try {
        return VoucherHelper::populateVoucherFromPost($voucher, $request);
    } finally {
        Craft::$app->set('request', $consoleRequest);
    }
};

$newVoucher = static fn(): Voucher => new Voucher(['typeId' => $source->typeId, 'siteId' => $source->siteId]);
$load = static fn(int $id): Voucher => Voucher::find()->id($id)->siteId($source->siteId)->status(null)->one();

// The form's fields, as they're shown again after a failed save
$form = static function(Voucher $voucher) use ($view): string {
    return $view->renderString("{% import 'gift-voucher/vouchers/_fields' as fields %}{{ fields.generalFields(voucher) }}", ['voucher' => $voucher], View::TEMPLATE_MODE_CP);
};

$priceValue = static function(string $html): ?string {
    if (!preg_match('/<input[^>]*\bname="price"[^>]*>/', $html, $input)) {
        return null;
    }

    return preg_match('/\bvalue="([^"]*)"/', $input[0], $value) ? $value[1] : '';
};

$transaction = Craft::$app->getDb()->beginTransaction();

try {
    Craft::$app->set('formattingLocale', Craft::$app->getI18n()->getLocaleById('en-US'));

    // A blank price is refused, for enabled and disabled vouchers
    foreach (['1' => 'enabled', '' => 'disabled'] as $enabled => $status) {
        foreach (['' => 'blank', '  ' => 'spaces only'] as $price => $label) {
            $voucher = $populate($newVoucher(), ['price' => $price, 'enabled' => (string)$enabled]);
            check("A new {$status} voucher with a {$label} price isn't saved", !$elements->saveElement($voucher));
            check("A new {$status} voucher with a {$label} price has one error, on Price", array_keys($voucher->getErrors()) === ['price'] && count($voucher->getErrors('price')) === 1);

            // The save action uses the live scenario for enabled vouchers, where Commerce requires a price as well
            $voucher->setScenario(Voucher::SCENARIO_LIVE);
            check("A new {$status} voucher with a {$label} price still has one Price error in the live scenario", !$voucher->validate(['price']) && count($voucher->getErrors('price')) === 1);
        }
    }

    // The form shows what was typed, along with the error
    $html = $form($voucher);
    check('The form keeps the price blank after a failed save', $priceValue($html) === '');
    check('The form shows the error', str_contains($html, $voucher->getFirstError('price')));

    // Issue #97: a blank SKU and price are both reported, unless the voucher type fills in the SKU
    $voucher = $populate($newVoucher(), ['price' => '', 'sku' => '']);
    check('A blank SKU and price fail validation instead of causing an error', !$voucher->validate() && $voucher->hasErrors('price') && ($voucher->hasErrors('sku') || $voucher->getType()->skuFormat));

    // Issue #112: a custom amount voucher doesn't need a price
    $voucher = $populate($newVoucher(), ['price' => '', 'customAmount' => '1', 'sku' => 'BLANK-CUSTOM-' . $suffix, 'slug' => 'blank-custom-' . $suffix]);
    check('A custom amount voucher saves with a blank price', $elements->saveElement($voucher) && storedPrice($voucher->id) === 0.0);

    // Issue #80: a voucher without a price still has a number to work with
    check('A voucher without a price returns 0 from `getPrice()`', $newVoucher()->getPrice() === 0.0);

    // A price of 0 is allowed
    $voucher = $populate($newVoucher(), ['price' => '0', 'sku' => 'BLANK-ZERO-' . $suffix, 'slug' => 'blank-zero-' . $suffix]);
    check('The form shows a price of 0', $priceValue($form($voucher)) === '0');
    check('A price of 0 saves', $elements->saveElement($voucher) && storedPrice($voucher->id) === 0.0);

    // An existing voucher
    $voucher = $populate($newVoucher(), ['price' => '1,250.50']);
    check('A price saves', $elements->saveElement($voucher) && storedPrice($voucher->id) === 1250.5);

    $existing = $populate($load($voucher->id), ['price' => '']);
    check('Clearing the price of an existing voucher is refused', !$elements->saveElement($existing) && $existing->hasErrors('price'));
    check('Its stored price is unchanged', storedPrice($voucher->id) === 1250.5);

    $existing = $populate($load($voucher->id), ['title' => 'Blank price edited ' . $suffix]);
    check('A request without a price keeps the price of an existing voucher', $elements->saveElement($existing) && storedPrice($voucher->id) === 1250.5);

    $existing = $populate($load($voucher->id), ['price' => '0']);
    check('An existing voucher can be changed to a price of 0', $elements->saveElement($existing) && storedPrice($voucher->id) === 0.0);

    // A new voucher has no price to keep, so it gets 0, as custom forms and scripts may rely on
    $voucher = $populate($newVoucher(), ['sku' => 'BLANK-MISSING-' . $suffix, 'slug' => 'blank-missing-' . $suffix]);
    check('A request without a price saves a new voucher with a price of 0', $elements->saveElement($voucher) && storedPrice($voucher->id) === 0.0);

    $voucher = $populate($newVoucher(), ['customAmount' => '1', 'sku' => 'BLANK-MISSING-CUSTOM-' . $suffix, 'slug' => 'blank-missing-custom-' . $suffix]);
    check('A request without a price is accepted for a new custom amount voucher', $elements->saveElement($voucher) && storedPrice($voucher->id) === 0.0);
} finally {
    $transaction->rollBack();
    Craft::$app->set('formattingLocale', $originalLocale);
}
