<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
// GIFT_VOUCHER_TEST_FIELD is the handle of an existing custom field, which is added to the code field layout as required.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
$fieldHandle = getenv('GIFT_VOUCHER_TEST_FIELD');

if (!$craftPath || !$voucherId || !$fieldHandle) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT, GIFT_VOUCHER_TEST_VOUCHER_ID, and GIFT_VOUCHER_TEST_FIELD for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\base\Element;
use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\fieldlayoutelements\CustomField;
use craft\helpers\DateTimeHelper;
use craft\models\FieldLayoutTab;
use verbb\giftvoucher\elements\Code;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }

    echo $name . ": PASS\n";
}

$commerce = Commerce::getInstance();
$elements = Craft::$app->getElements();
$fields = Craft::$app->getFields();

$field = $fields->getFieldByHandle($fieldHandle);

if (!$field) {
    throw new RuntimeException("No field with the handle “{$fieldHandle}”.");
}

$lineItemErrors = static function(Order $order): array {
    return array_filter($order->getErrors(), static fn(string $key): bool => str_starts_with($key, 'lineItems.'), ARRAY_FILTER_USE_KEY);
};

// The layout change, order and line item are database writes inside one rollback, so project config and other requests never see them.
$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $layout = $fields->getLayoutByType(Code::class);
    $tab = new FieldLayoutTab(['name' => 'Fixture', 'layout' => $layout]);
    $tab->setElements([new CustomField($field, ['required' => true])]);
    $layout->setTabs(array_merge($layout->getTabs(), [$tab]));

    if (!$fields->saveLayout($layout, false)) {
        throw new RuntimeException('Could not save the code field layout.');
    }

    check('The code field layout requires the field', (bool)$fields->getLayoutByType(Code::class)->getFieldByHandle($fieldHandle)?->required);

    // A voucher bought before the field existed, so its options have no value for it.
    $order = new Order([
        'number' => bin2hex(random_bytes(16)),
        'storeId' => $commerce->getStores()->getPrimaryStore()->id,
        'email' => 'completed-order-code-layout@example.test',
        'suppressEmails' => true,
    ]);
    $order->addLineItem($commerce->getLineItems()->create($order, ['purchasableId' => $voucherId]));

    if (!$elements->saveElement($order, false)) {
        throw new RuntimeException(json_encode($order->getErrors()));
    }

    $cart = Order::find()->id($order->id)->one();
    $cart->setScenario(Element::SCENARIO_LIVE);
    check('A cart still needs the required code field before checkout', !$cart->validate() && isset($lineItemErrors($cart)["lineItems.0.$fieldHandle"]));

    // Mark it complete without firing completion events, so no codes are generated inside the fixture.
    $cart->isCompleted = true;
    $cart->dateOrdered = DateTimeHelper::now();

    if (!$elements->saveElement($cart, false)) {
        throw new RuntimeException(json_encode($cart->getErrors()));
    }

    $completed = Order::find()->id($order->id)->one();
    $completed->setScenario(Element::SCENARIO_LIVE);
    $completed->validate();
    check('A completed order has no line item errors for the new code field', $lineItemErrors($completed) === []);

    $completed = Order::find()->id($order->id)->one();
    $completed->message = 'Status note';
    check('A completed order can still be saved with validation', $elements->saveElement($completed));
} finally {
    $transaction->rollBack();
}
