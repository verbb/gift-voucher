<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Read-only.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');

if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\models\FieldLayout;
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

// An amount no other attribute has, so a wrong one can't match. It isn't saved.
$voucher->price = 1234.5;

$price = $voucher->getAttributeHtml('price');
check('The Price column shows a price', $price !== '');
check('The card price matches the Price column', $voucher->getAttributeHtml('priceView') === $price);
check('The base price matches the Price column', $voucher->getAttributeHtml('basePrice') === $price);

// Craft 5.5 added card attributes, and Commerce 5.3 added its own. Earlier versions only show custom fields on cards.
if (!method_exists(Voucher::class, 'cardAttributes')) {
    echo "Card attributes: SKIPPED on this version of Craft\n";

    return;
}

foreach (array_keys(Voucher::cardAttributes()) as $attribute) {
    try {
        $voucher->getAttributeHtml($attribute);
        $rendered = true;
    } catch (Throwable $e) {
        echo $attribute . ': ' . $e->getMessage() . "\n";
        $rendered = false;
    }

    check("The {$attribute} card attribute renders", $rendered);
}

// The card attributes a voucher type can have stored, on the layout in memory only
$layout = $voucher->getFieldLayout();
$storedCardView = $layout->getCardView();

$cardViews = [
    'the stored layout' => $storedCardView,
    'a layout with no stored card attributes' => (new FieldLayout(['type' => Voucher::class]))->getCardView(),
    'a layout with every card attribute' => array_keys(Voucher::cardAttributes()),
    'a layout with a field that no longer exists' => ['sku', 'priceView', 'layoutElement:00000000-0000-0000-0000-000000000000'],
    'a layout with an empty card' => [],
];

try {
    foreach ($cardViews as $name => $cardView) {
        $layout->setCardView($cardView);
        $html = $voucher->getCardBodyHtml();

        check("A card renders for {$name}", is_string($html));
        check("The price is on the card only when it's chosen, for {$name}", str_contains($html, $price) === (bool)array_intersect(['priceView', 'basePrice', 'price'], $cardView));
    }
} finally {
    $layout->setCardView($storedCardView);
}
