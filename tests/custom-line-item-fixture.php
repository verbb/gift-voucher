<?php
// Run against a development Craft application with Commerce 5.1+ and Gift Voucher installed.
// Checks that the template helpers and the Klaviyo Connect handler skip Commerce custom line items, which have no
// purchasable, and that a voucher's PDF URL and the PDF events take an option. The order is built in memory and never
// saved.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}
require_once $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\commerce\enums\LineItemType;
use fostercommerce\klaviyoconnect\events\AddLineItemCustomPropertiesEvent;
use verbb\giftvoucher\events\PdfEvent;
use verbb\giftvoucher\integrations\klaviyoconnect\KlaviyoConnect;
use verbb\giftvoucher\variables\GiftVoucherVariable;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

$commerce = Commerce::getInstance();
$order = new Order([
    'number' => bin2hex(random_bytes(16)),
    'storeId' => $commerce->getStores()->getPrimaryStore()->id,
]);
$voucherItem = $commerce->getLineItems()->create($order, ['purchasableId' => $voucherId]);
$customItem = $commerce->getLineItems()->create($order, [
    'sku' => 'CUSTOM-LINE-ITEM-FIXTURE',
    'description' => 'Custom line item fixture',
    'price' => 5,
    'promotionalPrice' => null,
], LineItemType::Custom);
$order->setLineItems([$voucherItem, $customItem]);

$variable = new GiftVoucherVariable();
check('A voucher line item is a voucher', $variable->isVoucher($voucherItem));
check('A voucher line item has a PDF URL', $variable->getPdfUrl($voucherItem) !== null);
check('A voucher passes its option to the PDF URL', str_contains($voucherItem->getPurchasable()->getPdfUrl($voucherItem, 'print'), 'option=print'));
check('A voucher PDF URL has no option unless one is given', !str_contains($voucherItem->getPurchasable()->getPdfUrl($voucherItem), 'option='));
check('The PDF events take an option that isn’t text', (new PdfEvent(['option' => ['size' => 'a4']]))->option === ['size' => 'a4']);
check('A custom line item is not a voucher', !$variable->isVoucher($customItem));
check('A custom line item has no PDF URL', $variable->getPdfUrl($customItem) === null);

// Klaviyo Connect is optional. Without it, stand in for its event class with the same name and properties, so the
// handler can still be called directly.
if (!class_exists(AddLineItemCustomPropertiesEvent::class)) {
    eval('namespace fostercommerce\klaviyoconnect\events; class AddLineItemCustomPropertiesEvent extends \yii\base\Event { public array $properties = []; public \craft\commerce\elements\Order $order; public \craft\commerce\models\LineItem $lineItem; public string $event; }');
    echo "Klaviyo Connect is not installed, using a stand-in event class.\n";
}

$event = new AddLineItemCustomPropertiesEvent([
    'properties' => ['ProductName' => 'Custom line item fixture'],
    'order' => $order,
    'lineItem' => $customItem,
    'event' => 'Placed Order',
]);
(new KlaviyoConnect())->addLineItemCustomProperties($event);
check('Klaviyo Connect properties for a custom line item are left alone', $event->properties === ['ProductName' => 'Custom line item fixture']);

// For a voucher, the handler adds the voucher's slug and URL to what Klaviyo Connect has already set.
$voucher = $voucherItem->getPurchasable();
$klaviyoProperties = ['ProductName' => 'Klaviyo name', 'SKU' => 'KLAVIYO-SKU', 'Quantity' => 1];
$event = new AddLineItemCustomPropertiesEvent([
    'properties' => $klaviyoProperties,
    'order' => $order,
    'lineItem' => $voucherItem,
    'event' => 'Placed Order',
]);
(new KlaviyoConnect())->addLineItemCustomProperties($event);
$expected = $klaviyoProperties + ['Slug' => $voucher->slug] + ($voucher->getUrl() ? ['ProductURL' => $voucher->getUrl()] : []);
check('A voucher line item keeps Klaviyo Connect\'s properties and gains its slug and URL', $event->properties === $expected);

$event = new AddLineItemCustomPropertiesEvent([
    'properties' => ['Slug' => 'klaviyo-slug', 'ProductURL' => 'https://example.test/klaviyo'],
    'order' => $order,
    'lineItem' => $voucherItem,
    'event' => 'Placed Order',
]);
(new KlaviyoConnect())->addLineItemCustomProperties($event);
check('A slug and URL Klaviyo Connect set itself are kept', $event->properties === ['Slug' => 'klaviyo-slug', 'ProductURL' => 'https://example.test/klaviyo']);

echo "Done\n";
