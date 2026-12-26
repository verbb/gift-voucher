<?php
// Run against a development Craft application with Commerce 5.1+ and Gift Voucher installed.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
$email = getenv('GIFT_VOUCHER_TEST_EMAIL') ?: 'custom-line-item@example.test';
if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\commerce\enums\LineItemType;
use craft\commerce\gateways\Dummy;
use craft\commerce\models\payments\DummyPaymentForm;
use craft\db\Query;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\records\Reservation;
use verbb\giftvoucher\storage\Session;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

$plugin = GiftVoucher::$plugin;
$commerce = Commerce::getInstance();
$originalStorage = $plugin->getCodeStorage();
$storage = new class extends Session {
    public array $keys = [];

    public function getCodeKeys(Order $order): array
    {
        return $this->keys;
    }
};
$plugin->set('codeStorage', $storage);
$gateway = null;
foreach ($commerce->getGateways()->getAllGateways() as $candidate) {
    if ($candidate instanceof Dummy) {
        $gateway = $candidate;
        break;
    }
}
if (!$gateway) {
    throw new RuntimeException('The development site must have a Dummy gateway.');
}

// Keep fixtures, order completion, ledger writes, and queued jobs inside one rollback.
$transaction = Craft::$app->getDb()->beginTransaction();
try {
    $applied = new Code([
        'voucherId' => $voucherId,
        'codeKey' => 'CUSTOM-LINE-' . bin2hex(random_bytes(8)),
        'originalAmount' => 20,
        'currentAmount' => 20,
        'enabled' => true,
    ]);
    if (!Craft::$app->getElements()->saveElement($applied)) {
        throw new RuntimeException(json_encode($applied->getErrors()));
    }

    $storage->keys = [$applied->codeKey];
    $order = new Order([
        'number' => bin2hex(random_bytes(16)),
        'storeId' => $commerce->getStores()->getPrimaryStore()->id,
        'gatewayId' => $gateway->id,
        'email' => $email,
        'suppressEmails' => true,
    ]);

    // Add the custom line first so completion reaches it before the voucher line.
    $custom = $commerce->getLineItems()->create($order, [
        'description' => 'Gift wrap',
        'sku' => 'GIFT-WRAP',
        'price' => 5,
        'taxCategoryId' => $commerce->getTaxCategories()->getDefaultTaxCategory()->id,
        'shippingCategoryId' => $commerce->getShippingCategories()->getDefaultShippingCategory($order->storeId)->id,
    ], LineItemType::Custom);
    $order->addLineItem($custom);

    // Fix the voucher line price while running the real order adjusters.
    $voucherLine = $commerce->getLineItems()->create($order, ['purchasableId' => $voucherId]);
    $voucherLine->setPrice(50);
    $voucherLine->setPromotionalPrice(null);
    $order->addLineItem($voucherLine);

    $order->setRecalculationMode(Order::RECALCULATION_MODE_ADJUSTMENTS_ONLY);
    if (!Craft::$app->getElements()->saveElement($order)) {
        throw new RuntimeException(json_encode($order->getErrors()));
    }

    // Payment consumes persisted adjustments even when browser code storage has gone away.
    $order = Order::find()->id($order->id)->one();
    $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
    $storage->keys = [];
    $adjustments = array_filter($order->getAdjustments(), static fn($adjustment): bool => $adjustment->type === 'voucher');
    check('Voucher applied alongside the custom line', count($adjustments) === 1 && (float)reset($adjustments)->amount === -20.0 && $order->getTotalPrice() > 0);

    if (version_compare($commerce->getVersion(), '5.2.1', '<')) {
        echo "Completing the order: SKIPPED, as Commerce before 5.2.1 can't complete an order with a custom line item\n";

        return;
    }

    $form = new DummyPaymentForm();
    $form->setAttributes(['firstName' => 'Test', 'lastName' => 'Shopper', 'number' => '4242424242424242', 'expiry' => '12/2030', 'cvv' => '123'], false);
    $redirect = null;
    $payment = null;
    $commerce->getPayments()->processPayment($order, $form, $redirect, $payment);
    check('Commerce completes the order', $order->isCompleted);

    $voucherLineId = null;
    foreach ($order->getLineItems() as $lineItem) {
        if ($lineItem->type !== LineItemType::Custom) {
            $voucherLineId = $lineItem->id;
        }
    }
    $generated = Code::find()->orderId($order->id)->lineItemId($voucherLineId)->status(null)->all();
    check('Purchased voucher line generates its code', count($generated) === 1 && (float)$generated[0]->originalAmount === 50.0);

    $balance = (float)(new Query())->select('currentAmount')->from('{{%giftvoucher_codes}}')->where(['id' => $applied->id])->scalar();
    check('Applied code is debited', $balance === 0.0);
    check('Applied code reservation is spent', (int)Reservation::find()->where(['orderId' => $order->id, 'codeId' => $applied->id, 'status' => 'spent'])->count() === 1);
    check('Applied code is redeemed once', (int)(new Query())->from('{{%giftvoucher_redemptions}}')->where(['orderId' => $order->id, 'codeId' => $applied->id])->count() === 1);
} finally {
    $plugin->set('codeStorage', $originalStorage);
    $transaction->rollBack();
}
