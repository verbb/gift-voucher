<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
// Checks that Gift Voucher listens for Klaviyo Connect's line item event when Craft creates it before Klaviyo Connect, as
// it does on every request, and that the event reaches the handler. Nothing is saved, and nothing is sent to Klaviyo.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}
require_once $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\commerce\models\LineItem;
use fostercommerce\klaviyoconnect\events\AddLineItemCustomPropertiesEvent;
use fostercommerce\klaviyoconnect\services\Track;
use verbb\giftvoucher\GiftVoucher;
use yii\base\Event;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

$plugins = Craft::$app->getPlugins();
$plugin = GiftVoucher::$plugin;
$eventName = 'addLineItemCustomProperties';

$properties = [];
foreach (['_plugins', '_storedPluginInfo', '_pluginsLoaded', '_loadingPlugins'] as $name) {
    $properties[$name] = new ReflectionProperty($plugins, $name);
}
$original = array_map(fn(ReflectionProperty $property) => $property->getValue($plugins), $properties);

// Creates Gift Voucher again with the plugins service in the state it's in part-way through loading plugins, when the
// stored info for every plugin is known but Klaviyo Connect hasn't been created. Returns whether the listener was added.
$listens = function(?bool $enabled) use ($plugins, $properties, $original, $eventName): bool {
    Event::off(Track::class, $eventName);

    $created = $original['_plugins'];
    unset($created['klaviyoconnect'], $created['gift-voucher']);
    $stored = $original['_storedPluginInfo'];
    unset($stored['klaviyoconnect']);

    if ($enabled !== null) {
        $stored['klaviyoconnect'] = ['enabled' => $enabled];
    }

    $properties['_plugins']->setValue($plugins, $created);
    $properties['_storedPluginInfo']->setValue($plugins, $stored);
    $properties['_pluginsLoaded']->setValue($plugins, false);
    $properties['_loadingPlugins']->setValue($plugins, true);

    try {
        $plugins->createPlugin('gift-voucher', $stored['gift-voucher']);
    } finally {
        foreach ($properties as $name => $property) {
            $property->setValue($plugins, $original[$name]);
        }
    }

    return class_exists(Track::class) && Event::hasHandlers(Track::class, $eventName);
};

try {
    if (!class_exists(Track::class)) {
        check('Klaviyo Connect enabled with its files missing: no listener and no error', !$listens(true));

        eval('namespace fostercommerce\klaviyoconnect\services; class Track extends \yii\base\Component { public const ADD_LINE_ITEM_CUSTOM_PROPERTIES = \'addLineItemCustomProperties\'; }');
        eval('namespace fostercommerce\klaviyoconnect\events; class AddLineItemCustomPropertiesEvent extends \yii\base\Event { public array $properties = []; public \craft\commerce\elements\Order $order; public \craft\commerce\models\LineItem $lineItem; public string $event; }');
        echo "Klaviyo Connect is not installed, using stand-in classes.\n";
    }

    check('Klaviyo Connect not installed: no listener', !$listens(null));
    check('Klaviyo Connect disabled: no listener', !$listens(false));
    check('Klaviyo Connect enabled but not created yet: the listener is added', $listens(true));

    $order = new Order([
        'number' => bin2hex(random_bytes(16)),
        'storeId' => Commerce::getInstance()->getStores()->getPrimaryStore()->id,
    ]);
    $trigger = static function(LineItem $lineItem, array $properties) use ($order): array {
        $event = new AddLineItemCustomPropertiesEvent([
            'properties' => $properties,
            'order' => $order,
            'lineItem' => $lineItem,
            'event' => 'Placed Order',
        ]);
        Event::trigger(Track::class, Track::ADD_LINE_ITEM_CUSTOM_PROPERTIES, $event);

        return $event->properties;
    };

    $voucherItem = Commerce::getInstance()->getLineItems()->create($order, ['purchasableId' => $voucherId]);
    $voucher = $voucherItem->getPurchasable();
    $expected = ['ProductName' => 'Fixture', 'Slug' => $voucher->slug] + ($voucher->getUrl() ? ['ProductURL' => $voucher->getUrl()] : []);
    check('The event adds the voucher’s slug and URL', $trigger($voucherItem, ['ProductName' => 'Fixture']) === $expected);

    // A line item whose purchasable has since been deleted
    $deletedItem = new LineItem(['purchasableId' => null]);
    $deletedItem->setOrder($order);
    check('A line item with no purchasable is left alone', $trigger($deletedItem, ['ProductName' => 'Deleted']) === ['ProductName' => 'Deleted']);
} finally {
    Event::off(Track::class, $eventName);
    GiftVoucher::$plugin = $plugin;
}

echo "Klaviyo Connect listener fixture complete.\n";
