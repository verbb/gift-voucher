<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// Checks that a customer who leaves an off-site payment can change the voucher on their cart and pay another way, that the
// first payment's value stays held until the order completes, and that value is never spent twice if both payments succeed.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
$purchasableId = (int)getenv('GIFT_VOUCHER_TEST_PURCHASABLE_ID');

if (!$craftPath || !$voucherId || !$purchasableId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT, GIFT_VOUCHER_TEST_VOUCHER_ID, and GIFT_VOUCHER_TEST_PURCHASABLE_ID for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\commerce\Plugin as Commerce;
use craft\commerce\adjusters\Tax;
use craft\commerce\elements\Order;
use craft\commerce\errors\PaymentException;
use craft\commerce\gateways\Dummy;
use craft\commerce\models\Transaction;
use craft\commerce\models\payments\DummyPaymentForm;
use craft\commerce\records\Transaction as TransactionRecord;
use craft\commerce\services\OrderAdjustments;
use craft\db\Query;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\storage\Session;
use yii\base\Event;

$failures = 0;

function check(string $name, bool $condition): void
{
    global $failures;
    $failures += $condition ? 0 : 1;
    echo $name . ': ' . ($condition ? 'PASS' : 'FAIL') . "\n";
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

// The site's own tax rates would change the totals checked below.
Event::on(OrderAdjustments::class, OrderAdjustments::EVENT_REGISTER_ORDER_ADJUSTERS, static function($event): void {
    $event->types = array_values(array_filter($event->types, static fn(string $type): bool => !is_a($type, Tax::class, true)));
});

$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $newCode = static function(float $amount) use ($voucherId): Code {
        $code = new Code(['voucherId' => $voucherId, 'codeKey' => 'RETRY-' . bin2hex(random_bytes(8)), 'originalAmount' => $amount, 'currentAmount' => $amount, 'enabled' => true]);

        if (!Craft::$app->getElements()->saveElement($code)) {
            throw new RuntimeException(json_encode($code->getErrors()));
        }

        return $code;
    };
    $load = static fn(Order $order): Order => Order::find()->id($order->id)->status(null)->one();
    $saveCart = static function(Order $order, ?Code $code) use ($storage, $load): Order {
        $storage->keys = $code ? [$code->codeKey] : [];
        $order->setRecalculationMode(Order::RECALCULATION_MODE_ADJUSTMENTS_ONLY);

        if (!Craft::$app->getElements()->saveElement($order)) {
            throw new RuntimeException(json_encode($order->getErrors()));
        }

        return $load($order);
    };
    $newCart = static function(?Code $code, float $price) use ($commerce, $gateway, $saveCart, $purchasableId): Order {
        $order = new Order(['number' => bin2hex(random_bytes(16)), 'storeId' => $commerce->getStores()->getPrimaryStore()->id, 'gatewayId' => $gateway->id, 'email' => 'changed-cart-retry@example.test', 'suppressEmails' => true]);
        $item = $commerce->getLineItems()->create($order, ['purchasableId' => $purchasableId]);
        $item->setPrice($price);
        $item->setPromotionalPrice(null);
        $order->addLineItem($item);

        return $saveCart($order, $code);
    };
    $changeCart = static function(Order $order, ?Code $code, float $price) use ($load, $saveCart): Order {
        $order = $load($order);

        foreach ($order->getLineItems() as $item) {
            $item->setPrice($price);
            $item->setPromotionalPrice(null);
        }

        return $saveCart($order, $code);
    };
    // What Commerce saves when a gateway answers with a redirect, and the customer is sent to it.
    $sendOffSite = static function(Order $order, ?float $amount = null) use ($commerce, $plugin): Transaction {
        try {
            $plugin->getReservations()->reserveOrder($order, true);
        } catch (RuntimeException $e) {
            check('An off-site payment can start (' . $e->getMessage() . ')', false);
        }

        $payment = $commerce->getTransactions()->createTransaction($order, null, TransactionRecord::TYPE_PURCHASE);
        $payment->status = TransactionRecord::STATUS_REDIRECT;

        if ($amount !== null) {
            $payment->amount = $payment->paymentAmount = $amount;
        }

        $commerce->getTransactions()->saveTransaction($payment);

        return $payment;
    };
    // What a gateway's webhook saves in a later request, when the customer approves the payment. Returns the error, if any.
    $approve = static function(Transaction $payment, string $status = TransactionRecord::STATUS_SUCCESS) use ($commerce): ?string {
        $child = $commerce->getTransactions()->createTransaction(null, $commerce->getTransactions()->getTransactionByHash($payment->hash));
        $child->status = $status;

        try {
            $commerce->getTransactions()->saveTransaction($child);
        } catch (Throwable $e) {
            return $e->getMessage();
        }

        return null;
    };
    // Returns null when the payment went through, or the message the customer gets.
    $pay = static function(Order $order, string $number) use ($commerce, $load): ?string {
        $order = $load($order);
        $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
        $form = new DummyPaymentForm();
        $form->setAttributes(['firstName' => 'Test', 'lastName' => 'Shopper', 'number' => $number, 'expiry' => '12/2030', 'cvv' => '123'], false);
        $redirect = null;
        $payment = null;

        try {
            $commerce->getPayments()->processPayment($order, $form, $redirect, $payment);
        } catch (PaymentException $e) {
            return $e->getMessage();
        }

        return null;
    };
    $good = '4242424242424242';
    $bad = '4111111111111111';
    $hold = static fn(Order $order): array => (new Query())->select(['status', 'amount'])->from('{{%giftvoucher_reservations}}')->where(['orderNumber' => $order->number])->one() ?: ['status' => null, 'amount' => null];
    $balance = static fn(Code $code): float => (float)(new Query())->select('currentAmount')->from('{{%giftvoucher_codes}}')->where(['id' => $code->id])->scalar();
    $redeemed = static fn(Order $order): float => (float)(new Query())->from('{{%giftvoucher_redemptions}}')->where(['orderId' => $order->id])->sum('amount');

    $code = $newCode(60);
    $order = $newCart($code, 100);
    $first = $sendOffSite($order);
    $changeCart($order, null, 100);
    check('Code removed: a declined card leaves the value held for the open payment', $pay($order, $bad) === Craft::t('commerce', 'Dummy gateway payment failed.') && $hold($order) == ['status' => 'held', 'amount' => 60]);
    $error = $pay($order, $good);
    check('Code removed: another card is accepted (' . ($error ?? 'no error') . ')', $error === null && $load($order)->isCompleted);
    check('Code removed: the code gets its value back', $hold($order)['status'] === 'released' && $balance($code) === 60.0 && $redeemed($order) === 0.0);
    $approve($first);
    check('Code removed: the first payment succeeding later doesn’t use the code', $balance($code) === 60.0 && $redeemed($order) === 0.0 && $plugin->getReservations()->getHeldAmount($code->id) === 0.0);

    // The voucher now covers the whole cart, so Commerce completes the order without charging the card.
    $code = $newCode(60);
    $order = $newCart($code, 100);
    $first = $sendOffSite($order);
    $changeCart($order, $code, 50);
    $error = $pay($order, $good);
    check('Voucher covers less: the order completes (' . ($error ?? 'no error') . ')', $error === null && $load($order)->isCompleted);
    check('Voucher covers less: only what the order uses is redeemed', $hold($order)['status'] === 'spent' && $redeemed($order) === 50.0 && $balance($code) === 10.0);
    $approve($first);
    check('Voucher covers less: the first payment succeeding later doesn’t redeem it again', $redeemed($order) === 50.0 && $balance($code) === 10.0);

    // Both payments are off-site, and the first one succeeds while the second is open.
    $code = $newCode(60);
    $order = $newCart($code, 100);
    $first = $sendOffSite($order);
    $order = $changeCart($order, $code, 50);
    $second = $sendOffSite($order, 5);
    check('Two off-site payments: the value stays held for the first', $hold($order) == ['status' => 'held', 'amount' => 60]);
    $error = $approve($first);
    check('Two off-site payments: the first completes the order (' . ($error ?? 'no error') . ')', $load($order)->isCompleted && $redeemed($order) === 50.0 && $balance($code) === 10.0);
    $approve($second);
    check('Two off-site payments: the second doesn’t redeem it again', $redeemed($order) === 50.0 && $balance($code) === 10.0);

    // The code covers these carts, as it does when a customer only pays tax or shipping, so set the amount being paid.
    $code = $newCode(100);
    $order = $newCart($code, 50);
    $sendOffSite($order, 5);
    $changeCart($order, $code, 80);
    $error = $pay($order, $good);
    check('Voucher covers more: the order completes (' . ($error ?? 'no error') . ')', $error === null && $load($order)->isCompleted);
    check('Voucher covers more: all of it is redeemed', $hold($order)['status'] === 'spent' && $redeemed($order) === 80.0 && $balance($code) === 20.0);

    $code = $newCode(100);
    $order = $newCart($code, 50);
    $sendOffSite($order, 5);
    $otherOrder = $newCart($code, 40);
    $changeCart($order, $code, 80);
    $sendOffSite($otherOrder, 5);
    check('Voucher covers more than is left: the payment is refused', $pay($order, $good) !== null && !$load($order)->isCompleted);
    check('Voucher covers more than is left: both holds stay as they were', $hold($order) == ['status' => 'held', 'amount' => 50] && $hold($otherOrder) == ['status' => 'held', 'amount' => 40]);
} finally {
    $plugin->set('codeStorage', $originalStorage);
    $transaction->rollBack();
}

exit($failures ? 1 : 0);
