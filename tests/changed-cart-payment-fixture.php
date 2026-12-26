<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// Checks that an off-site payment still completes its order when the voucher on the cart changed while it was open, and
// that the same voucher value is never spent on two orders.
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
use craft\commerce\db\Table as CommerceTable;
use craft\commerce\elements\Order;
use craft\commerce\gateways\Dummy;
use craft\commerce\models\Transaction;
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

// What a listener on Commerce's paid and authorized events sees on each order, such as one that ships it.
$paidEvents = [];

foreach ([Order::EVENT_AFTER_ORDER_PAID, Order::EVENT_AFTER_ORDER_AUTHORIZED] as $eventName) {
    Event::on(Order::class, $eventName, static function(Event $event) use (&$paidEvents): void {
        /** @var Order $order */
        $order = $event->sender;
        $paidEvents[$order->number][$event->name] = [$order->getOutstandingBalance(), $order->datePaid];
    });
}

$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $newCode = static function(float $amount) use ($voucherId): Code {
        $code = new Code(['voucherId' => $voucherId, 'codeKey' => 'CHANGED-' . bin2hex(random_bytes(8)), 'originalAmount' => $amount, 'currentAmount' => $amount, 'enabled' => true]);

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
        $order = new Order(['number' => bin2hex(random_bytes(16)), 'storeId' => $commerce->getStores()->getPrimaryStore()->id, 'gatewayId' => $gateway->id, 'email' => 'changed-cart@example.test', 'suppressEmails' => true]);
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
    $sendOffSite = static function(Order $order, ?float $amount = null, string $type = TransactionRecord::TYPE_PURCHASE) use ($commerce, $plugin): Transaction {
        $plugin->getReservations()->reserveOrder($order, true);
        $payment = $commerce->getTransactions()->createTransaction($order, null, $type);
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
    // The payment goes through, but another plugin's error stops the order completing.
    $approveWithoutCompleting = static function(Transaction $payment) use ($approve): ?string {
        Event::on(Order::class, Order::EVENT_BEFORE_COMPLETE_ORDER, $break = static function(): void {
            throw new RuntimeException('Broken by another plugin.');
        });
        $error = $approve($payment);
        Event::off(Order::class, Order::EVENT_BEFORE_COMPLETE_ORDER, $break);
        // Commerce keeps this lock until the request ends when a listener throws.
        Craft::$app->getMutex()->release('orderComplete:' . $payment->orderId);

        return $error;
    };
    // What Commerce saves when staff capture or refund an approved payment. Returns the error, if any.
    $followUp = static function(Transaction $payment, string $type, ?float $amount = null) use ($commerce): ?string {
        $child = $commerce->getTransactions()->createTransaction(null, $commerce->getTransactions()->getChildrenByTransactionId($payment->id)[0], $type);
        $child->status = TransactionRecord::STATUS_SUCCESS;

        if ($amount !== null) {
            $child->amount = $child->paymentAmount = $amount;
        }

        try {
            $commerce->getTransactions()->saveTransaction($child);
        } catch (Throwable $e) {
            return $e->getMessage();
        }

        return null;
    };
    // Staff release the hold, and another order takes all of it before the payment is approved.
    $giveToOtherOrder = static function(Order $order, Code $code) use ($plugin, $newCart): Order {
        $reservationId = (int)(new Query())->select('id')->from('{{%giftvoucher_reservations}}')->where(['orderNumber' => $order->number])->scalar();
        $plugin->getReservations()->releaseReservation($reservationId, 'Released manually from the control panel.');
        $otherOrder = $newCart($code, 60);
        $plugin->getReservations()->reserveOrder($otherOrder, true);

        return $otherOrder;
    };
    // The columns the control panel's order index and any reports read.
    $stored = static function(Order $order): array {
        $row = (new Query())->select(['totalPrice', 'totalPaid', 'paidStatus', 'datePaid', 'dateAuthorized'])->from(CommerceTable::ORDERS)->where(['id' => $order->id])->one();

        return ['totalPrice' => (float)$row['totalPrice'], 'totalPaid' => (float)$row['totalPaid']] + $row;
    };
    // Commerce 5.5.0 and up.
    $firstPaid = static fn(Order $order): mixed => property_exists($order, 'dateFirstPaid') ? $order->dateFirstPaid : null;
    $hold = static fn(Order $order): array => (new Query())->select(['status', 'amount'])->from('{{%giftvoucher_reservations}}')->where(['orderNumber' => $order->number])->one() ?: ['status' => null, 'amount' => null];
    $balance = static fn(Code $code): float => (float)(new Query())->select('currentAmount')->from('{{%giftvoucher_codes}}')->where(['id' => $code->id])->scalar();
    $redeemed = static fn(Order $order): float => (float)(new Query())->from('{{%giftvoucher_redemptions}}')->where(['orderId' => $order->id])->sum('amount');

    foreach ([TransactionRecord::STATUS_SUCCESS, TransactionRecord::STATUS_PROCESSING] as $status) {
        $code = $newCode(60);
        $order = $newCart($code, 100);
        $payment = $sendOffSite($order);
        $changeCart($order, null, 100);
        $error = $approve($payment, $status);
        $order = $load($order);
        check("Code removed, payment $status: the order completes (" . ($error ?? 'no error') . ')', $order->isCompleted && $order->getTotalPrice() === 100.0);
        check("Code removed, payment $status: the code keeps its value", $hold($order)['status'] === 'released' && $balance($code) === 60.0 && $redeemed($order) === 0.0);
    }

    $code = $newCode(60);
    $order = $newCart($code, 100);
    $payment = $sendOffSite($order);
    $changeCart($order, $code, 50);
    $error = $approve($payment);
    $order = $load($order);
    check('Voucher covers less: the order completes (' . ($error ?? 'no error') . ')', $order->isCompleted);
    check('Voucher covers less: only what the order uses is redeemed', $hold($order)['status'] === 'spent' && $balance($code) === 10.0 && $redeemed($order) === 50.0);
    check('Voucher covers less: nothing is still held', $plugin->getReservations()->getHeldAmount($code->id) === 0.0);

    // The code covers these carts, as it does when a customer only pays tax or shipping, so set the amount being paid.
    $code = $newCode(100);
    $order = $newCart($code, 50);
    $payment = $sendOffSite($order, 5);
    $changeCart($order, $code, 80);
    $error = $approve($payment);
    $order = $load($order);
    check('Voucher covers more: the order completes (' . ($error ?? 'no error') . ')', $order->isCompleted);
    check('Voucher covers more: all of it is redeemed', $hold($order)['status'] === 'spent' && $balance($code) === 20.0 && $redeemed($order) === 80.0);

    $code = $newCode(100);
    $order = $newCart($code, 50);
    $payment = $sendOffSite($order, 5);
    $otherOrder = $newCart($code, 40);
    $changeCart($order, $code, 80);
    $sendOffSite($otherOrder, 5);
    $error = $approve($payment);
    $order = $load($order);
    check('Voucher covers more than is left: the order completes (' . ($error ?? 'no error') . ')', $order->isCompleted);
    check('Voucher covers more than is left: the discount is lowered to what the code had', $order->getTotalPrice() === 20.0 && $redeemed($order) === 60.0);
    check('Voucher covers more than is left: the order is stored as part paid', $stored($order) === ['totalPrice' => 20.0, 'totalPaid' => 5.0, 'paidStatus' => Order::PAID_STATUS_PARTIAL, 'datePaid' => null, 'dateAuthorized' => null]);
    check('Voucher covers more than is left: the other order keeps its hold', $hold($otherOrder) == ['status' => 'held', 'amount' => 40] && $balance($code) === 40.0);

    $code = $newCode(60);
    $order = $newCart($code, 100);
    $payment = $sendOffSite($order);
    $otherOrder = $giveToOtherOrder($order, $code);
    $error = $approve($payment);
    $order = $load($order);
    check('Value taken by another order: the paid order completes (' . ($error ?? 'no error') . ')', $order->isCompleted);
    check('Value taken by another order: the discount is removed and the difference is owing', $order->getTotalPrice() === 100.0 && $order->getOutstandingBalance() === 60.0);
    check('Value taken by another order: the order is stored as part paid', $stored($order) === ['totalPrice' => 100.0, 'totalPaid' => 40.0, 'paidStatus' => Order::PAID_STATUS_PARTIAL, 'datePaid' => null, 'dateAuthorized' => null] && $firstPaid($order) === null);
    // A known limit. Commerce decides to raise this before the order completes, and it can't be stopped from there.
    check('Value taken by another order: Commerce still raises its paid event, with a balance owing', ($paidEvents[$order->number] ?? []) === [Order::EVENT_AFTER_ORDER_PAID => [60.0, null]]);
    check('Value taken by another order: the other order keeps it', $hold($otherOrder) == ['status' => 'held', 'amount' => 60] && $redeemed($order) === 0.0 && $balance($code) === 60.0);

    // The same for a gateway that only authorizes the card, to be captured later.
    $code = $newCode(60);
    $order = $newCart($code, 100);
    $payment = $sendOffSite($order, null, TransactionRecord::TYPE_AUTHORIZE);
    $otherOrder = $giveToOtherOrder($order, $code);
    $error = $approve($payment);
    $order = $load($order);
    check('Authorized, value taken by another order: the order completes (' . ($error ?? 'no error') . ')', $order->isCompleted);
    check('Authorized, value taken by another order: the order isn’t stored as authorized', $stored($order) === ['totalPrice' => 100.0, 'totalPaid' => 0.0, 'paidStatus' => Order::PAID_STATUS_UNPAID, 'datePaid' => null, 'dateAuthorized' => null]);
    check('Authorized, value taken by another order: Commerce still raises its authorized event, with a balance owing', ($paidEvents[$order->number] ?? []) === [Order::EVENT_AFTER_ORDER_AUTHORIZED => [100.0, null]]);
    check('Authorized, value taken by another order: the other order keeps it', $hold($otherOrder) == ['status' => 'held', 'amount' => 60] && $redeemed($order) === 0.0);

    // Commerce before 5.7.9 can turn a completed order back into a cart, when a copy that was loaded earlier is saved. Its
    // code has been redeemed by then, and some of that can have been returned since.
    foreach (['Reopened order' => 40.0, 'Reopened order with some value returned' => 30.0] as $name => $used) {
        $code = $newCode(100);
        $order = $newCart($code, 40);
        $payment = $sendOffSite($order, 5);
        $latePayment = $sendOffSite($order, 5);
        $approve($payment);

        if ($used < 40) {
            // Staff lower the price of the completed order, which recalculates it.
            $changeCart($order, null, $used);
        }

        Craft::$app->getDb()->createCommand()->update(CommerceTable::ORDERS, ['isCompleted' => false, 'dateOrdered' => null], ['id' => $order->id])->execute();
        $changeCart($order, $code, 100);
        $error = $approve($latePayment);
        $order = $load($order);
        check("$name: a payment that was still open completes it (" . ($error ?? 'no error') . ')', $order->isCompleted);
        check("$name: the discount is lowered to what was redeemed", $order->getTotalPrice() === 100.0 - $used && $hold($order) == ['status' => 'spent', 'amount' => $used]);
        check("$name: the code isn’t redeemed again", $redeemed($order) === $used && $balance($code) === 100.0 - $used);
    }

    // A later capture or refund makes Commerce try again to complete an order that's stuck as a cart.
    foreach (['Captured' => [TransactionRecord::TYPE_AUTHORIZE, TransactionRecord::TYPE_CAPTURE, null, 40.0], 'Partly refunded' => [TransactionRecord::TYPE_PURCHASE, TransactionRecord::TYPE_REFUND, 10.0, 30.0]] as $name => [$type, $followUpType, $amount, $paid]) {
        $code = $newCode(60);
        $order = $newCart($code, 100);
        $payment = $sendOffSite($order, null, $type);
        $approveWithoutCompleting($payment);
        $changeCart($order, null, 100);
        $error = $followUp($payment, $followUpType, $amount);
        $order = $load($order);
        check("$name after the order didn’t complete: it completes (" . ($error ?? 'no error') . ')', $order->isCompleted && $order->getTotalPrice() === 100.0 && $order->getTotalPaid() === $paid);
        check("$name after the order didn’t complete: the code keeps its value", $hold($order)['status'] === 'released' && $balance($code) === 60.0 && $redeemed($order) === 0.0);
    }

    // A full refund leaves the order no different to one that was never paid.
    $code = $newCode(60);
    $order = $newCart($code, 100);
    $payment = $sendOffSite($order);
    $error = $approveWithoutCompleting($payment);
    $followUp($payment, TransactionRecord::TYPE_REFUND);
    $giveToOtherOrder($order, $code);

    try {
        $load($order)->markAsComplete();
        $refused = false;
    } catch (RuntimeException) {
        $refused = true;
    }

    check('Payment fully refunded: an order using another order’s value is refused', $error === 'Broken by another plugin.' && $refused && !$load($order)->isCompleted);

    // Checking out without a payment has to keep refusing a voucher that's no longer available.
    $code = $newCode(60);
    $order = $newCart($code, 60);
    $otherOrder = $newCart($code, 60);
    $plugin->getReservations()->reserveOrder($otherOrder, true);

    try {
        $order->markAsComplete();
        $refused = false;
    } catch (RuntimeException) {
        $refused = true;
    }

    check('No payment taken: an order using another order’s value is refused', $refused && !$load($order)->isCompleted);
} finally {
    $plugin->set('codeStorage', $originalStorage);
    $transaction->rollBack();
}

exit($failures ? 1 : 0);
