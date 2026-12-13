<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
// Checks that recalculating a completed order keeps the voucher value it redeemed at checkout, after code storage
// has been cleared, as the control panel's "Recalculate order" does.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
$purchasableId = (int)getenv('GIFT_VOUCHER_TEST_PURCHASABLE_ID');

if (!$craftPath || !$voucherId || !$purchasableId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT, GIFT_VOUCHER_TEST_VOUCHER_ID, and GIFT_VOUCHER_TEST_PURCHASABLE_ID for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\commerce\gateways\Dummy;
use craft\commerce\models\payments\DummyPaymentForm;
use craft\db\Query;
use craft\helpers\Db;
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
$storage = new class () extends Session {
    public array $keys = [];

    public function getCodeKeys(Order $order): array
    {
        return $this->keys;
    }

    public function setCodes(array $codes, Order $order): bool
    {
        $this->keys = [];

        return true;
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
    $newCode = static function(float $amount) use ($voucherId): Code {
        $code = new Code([
            'voucherId' => $voucherId,
            'codeKey' => 'RECALCULATE-' . bin2hex(random_bytes(8)),
            'originalAmount' => $amount,
            'currentAmount' => $amount,
            'enabled' => true,
        ]);

        if (!Craft::$app->getElements()->saveElement($code)) {
            throw new RuntimeException(json_encode($code->getErrors()));
        }

        return $code;
    };
    $newOrder = static function(array $codes, float $price) use ($commerce, $gateway, $storage, $purchasableId): Order {
        $storage->keys = array_map(static fn(Code $code): string => $code->codeKey, $codes);
        $order = new Order([
            'number' => bin2hex(random_bytes(16)),
            'storeId' => $commerce->getStores()->getPrimaryStore()->id,
            'gatewayId' => $gateway->id,
            'email' => 'completed-order-recalculation@example.test',
            'suppressEmails' => true,
        ]);
        $item = $commerce->getLineItems()->create($order, ['purchasableId' => $purchasableId]);
        // Fix the line price while running the real order adjusters.
        $item->setPrice($price);
        $item->setPromotionalPrice(null);
        $order->setRecalculationMode(Order::RECALCULATION_MODE_ADJUSTMENTS_ONLY);
        $order->addLineItem($item);

        if (!Craft::$app->getElements()->saveElement($order)) {
            throw new RuntimeException(json_encode($order->getErrors()));
        }

        return Order::find()->id($order->id)->one();
    };
    $pay = static function(Order $order) use ($commerce): void {
        $form = new DummyPaymentForm();
        $form->setAttributes(['firstName' => 'Test', 'lastName' => 'Shopper', 'number' => '4242424242424242', 'expiry' => '12/2030', 'cvv' => '123'], false);
        $redirect = null;
        $payment = null;
        $commerce->getPayments()->processPayment($order, $form, $redirect, $payment);
    };
    // Recalculate a freshly loaded copy, as a control panel request would, keeping the fixed line price.
    $recalculate = static function(Order $order, ?float $price = null): Order {
        $order = Order::find()->id($order->id)->one();

        if ($price !== null) {
            $order->getLineItems()[0]->setPrice($price);
        }

        $order->setRecalculationMode(Order::RECALCULATION_MODE_ADJUSTMENTS_ONLY);
        $order->recalculate();

        return $order;
    };
    $voucherTotal = static fn(Order $order): float => round(array_sum(array_map(static fn($a): float => (float)$a->amount, array_filter($order->getAdjustments(), static fn($a): bool => $a->type === 'voucher'))), 2);
    $balance = static fn(Code $code): float => (float)(new Query())->select('currentAmount')->from('{{%giftvoucher_codes}}')->where(['id' => $code->id])->scalar();
    $redemptions = static fn(Order $order): int => (int)(new Query())->from('{{%giftvoucher_redemptions}}')->where(['orderId' => $order->id])->count();

    $code = $newCode(30);
    $order = $newOrder([$code], 100);
    check('Checkout: the voucher applies', $voucherTotal($order) === -30.0 && $order->getTotalPrice() === 70.0);
    $pay($order);
    check('Checkout: the order completes and code storage is cleared', $order->isCompleted && $storage->keys === []);
    check('Checkout: the code is debited once', $balance($code) === 0.0 && $redemptions($order) === 1);

    $recalculated = $recalculate($order);
    check('Recalculate: the redeemed voucher stays on the order', $voucherTotal($recalculated) === -30.0);
    check('Recalculate: the order stays paid in full', $recalculated->getTotalPrice() === 70.0 && $recalculated->getOutstandingBalance() === 0.0);
    check('Recalculate: the code is not debited again', $balance($code) === 0.0 && $redemptions($order) === 1);

    $plugin->getReservations()->reserveOrder($recalculated);
    $plugin->getReservations()->redeemOrder($recalculated);
    check('Recalculate: the rebuilt adjustment matches the ledger', $balance($code) === 0.0 && $redemptions($order) === 1);

    $reduced = $recalculate($order, 20);
    check('Reduced order: the voucher covers no more than the new total', $voucherTotal($reduced) === -20.0 && $reduced->getTotalPrice() === 0.0);
    $restored = $recalculate($order, 100);
    check('Restored order: the full redeemed value comes back', $voucherTotal($restored) === -30.0 && $restored->getTotalPrice() === 70.0);

    // The value was redeemed whether or not the voucher it came from still exists.
    $names = static fn(Order $order): array => array_values(array_map(static fn($a): string => (string)$a->name, array_filter($order->getAdjustments(), static fn($a): bool => $a->type === 'voucher')));
    $title = $names($restored);
    Db::update('{{%elements}}', ['dateDeleted' => Db::prepareDateForDb(new DateTime())], ['id' => $voucherId]);
    $recalculated = $recalculate($order);
    check('Deleted voucher: the voucher stays on the order under its title', $voucherTotal($recalculated) === -30.0 && $names($recalculated) === $title && $title[0] !== $code->codeKey);
    Db::update('{{%giftvoucher_codes}}', ['voucherId' => null], ['id' => $code->id]);
    $recalculated = $recalculate($order);
    check('Purged voucher: the voucher stays on the order without its code as the name', $voucherTotal($recalculated) === -30.0 && $names($recalculated) === ['Gift Voucher']);
    Db::update('{{%giftvoucher_codes}}', ['voucherId' => $voucherId], ['id' => $code->id]);
    Db::update('{{%elements}}', ['dateDeleted' => null], ['id' => $voucherId]);

    // Value released back to the code no longer belongs to the order.
    Reservation::updateAll(['status' => 'released'], ['orderId' => $order->id, 'codeId' => $code->id]);
    check('Released hold: no voucher adjustment', $voucherTotal($recalculate($order)) === 0.0);

    // Incomplete carts still rely on code storage alone.
    $cartCode = $newCode(30);
    $cart = $newOrder([$cartCode], 100);
    $storage->keys = [];
    check('Incomplete cart without stored codes: no voucher adjustment', $voucherTotal($recalculate($cart)) === 0.0);
} finally {
    $plugin->set('codeStorage', $originalStorage);
    $transaction->rollBack();
}
