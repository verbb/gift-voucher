<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// Checks that saving a completed order can't put back voucher value that was returned to the code, such as from an order
// page that was opened before the return, and that every other change to a completed order's vouchers still works.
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
use craft\commerce\controllers\OrdersController;
use craft\commerce\db\Table as CommerceTable;
use craft\commerce\elements\Order;
use craft\commerce\gateways\Dummy;
use craft\commerce\models\OrderAdjustment;
use craft\commerce\models\payments\DummyPaymentForm;
use craft\commerce\services\OrderAdjustments;
use craft\commerce\services\Transactions;
use craft\db\Query;
use craft\helpers\Db;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\storage\Session;
use yii\base\Event;

$failures = 0;

function check(string $name, mixed $actual, mixed $expected = true): void
{
    global $failures;
    $passed = $actual === $expected;
    $failures += $passed ? 0 : 1;
    echo $name . ': ' . ($passed ? 'PASS' : 'FAIL, got ' . json_encode($actual) . ' instead of ' . json_encode($expected)) . "\n";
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
        $code = new Code(['voucherId' => $voucherId, 'codeKey' => 'STALE-' . bin2hex(random_bytes(8)), 'originalAmount' => $amount, 'currentAmount' => $amount, 'enabled' => true]);

        if (!Craft::$app->getElements()->saveElement($code)) {
            throw new RuntimeException(json_encode($code->getErrors()));
        }

        return $code;
    };
    $load = static fn(Order $order): Order => Order::find()->id($order->id)->status(null)->one();
    $save = static function(Order $order) use ($load): Order {
        // The order page validates an order before saving it, which is also when a masked code is put back.
        if (!$order->validate(null, false) || !Craft::$app->getElements()->saveElement($order, false)) {
            throw new RuntimeException(json_encode($order->getErrors()));
        }

        return $load($order);
    };
    // A completed order for $50 items.
    $complete = static function(array $codes, int $qty = 2, ?callable $payment = null) use ($commerce, $gateway, $storage, $purchasableId, $load): Order {
        $storage->keys = array_map(static fn(Code $code): string => $code->codeKey, $codes);
        $order = new Order(['number' => bin2hex(random_bytes(16)), 'storeId' => $commerce->getStores()->getPrimaryStore()->id, 'gatewayId' => $gateway->id, 'email' => 'stale-order@example.test', 'suppressEmails' => true]);
        $item = $commerce->getLineItems()->create($order, ['purchasableId' => $purchasableId, 'qty' => $qty]);
        $item->setPrice(50);
        $item->setPromotionalPrice(null);
        $order->setRecalculationMode(Order::RECALCULATION_MODE_ADJUSTMENTS_ONLY);
        $order->addLineItem($item);

        if (!Craft::$app->getElements()->saveElement($order)) {
            throw new RuntimeException(json_encode($order->getErrors()));
        }

        $order = $load($order);

        if ($payment) {
            $payment($order);
        } else {
            $order->markAsComplete();
        }

        return $load($order);
    };
    // What the order page has when it's opened.
    $openPage = static fn(Order $order): array => [
        'qty' => $load($order)->getLineItems()[0]->qty,
        'adjustments' => array_map(static fn(OrderAdjustment $a): array => ['id' => $a->id, 'type' => $a->type, 'name' => $a->name, 'description' => $a->description, 'amount' => $a->amount, 'included' => $a->included, 'sourceSnapshot' => $a->getSourceSnapshot()], $load($order)->getAdjustments()),
    ];
    // What Commerce does with what the page posts, without recalculating. An adjustment that's gone is added again.
    $savePage = static function(Order $order, array $page, ?callable $change = null) use ($commerce, $load, $save): Order {
        $order = $load($order);
        $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
        $items = $order->getLineItems();
        $items[0]->qty = $page['qty'];
        $order->setLineItems($items);
        $adjustments = [];

        foreach ($page['adjustments'] as $data) {
            $adjustment = ($data['id'] ? $commerce->getOrderAdjustments()->getOrderAdjustmentById($data['id']) : null) ?? new OrderAdjustment();
            $adjustment->setOrder($order);
            $adjustment->setAttributes(array_diff_key($data, ['id' => true, 'sourceSnapshot' => true]), false);
            $adjustment->setSourceSnapshot($data['sourceSnapshot']);
            $adjustments[] = $adjustment;
        }

        $order->setAdjustments($adjustments);

        if ($change) {
            $change($order);
        }

        return $save($order);
    };
    // Change the quantity, select Recalculate order, then save.
    $setQty = static function(Order $order, int $qty) use ($load, $save): Order {
        $order = $load($order);
        $items = $order->getLineItems();
        $items[0]->qty = $qty;
        $order->setLineItems($items);
        $order->setRecalculationMode(Order::RECALCULATION_MODE_ADJUSTMENTS_ONLY);
        $order->recalculate();
        $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);

        return $save($order);
    };
    $setAmounts = static function(array $page, array $amounts): array {
        foreach ($amounts as $i => $amount) {
            $page['adjustments'][$i]['amount'] = $amount;
        }

        return $page;
    };
    $pay = static function(Order $order) use ($commerce, $load): ?string {
        $form = new DummyPaymentForm();
        $form->setAttributes(['firstName' => 'Test', 'lastName' => 'Shopper', 'number' => '4242424242424242', 'expiry' => '12/2030', 'cvv' => '123'], false);
        $redirect = null;
        $payment = null;

        try {
            $commerce->getPayments()->processPayment($load($order), $form, $redirect, $payment);
        } catch (Throwable $e) {
            return $e->getMessage();
        }

        return null;
    };
    // Do something else, such as a return, while a payment is with the gateway.
    $duringPayment = static function(Order $order, callable $action) use ($pay): ?string {
        $done = false;
        $listener = static function() use (&$done, $action): void {
            if (!$done) {
                $done = true;
                $action();
            }
        };
        Event::on(Transactions::class, Transactions::EVENT_AFTER_CREATE_TRANSACTION, $listener);
        $error = $pay($order);
        Event::off(Transactions::class, Transactions::EVENT_AFTER_CREATE_TRANSACTION, $listener);

        return $error;
    };
    $balance = static fn(Code $code): float => (float)(new Query())->select('currentAmount')->from('{{%giftvoucher_codes}}')->where(['id' => $code->id])->scalar();
    // For each code: the voucher on the order, what the order redeemed, what its hold says and what's left on the code.
    $ledger = static fn(Order $order, Code ...$codes): array => array_map(static fn(Code $code): array => [
        round(array_sum(array_map(static fn(OrderAdjustment $a): float => $a->type === 'voucher' && (int)$a->sourceSnapshot['id'] === $code->id ? (float)$a->amount : 0.0, $load($order)->getAdjustments())), 2),
        (float)(new Query())->from('{{%giftvoucher_redemptions}}')->where(['orderId' => $order->id, 'codeId' => $code->id])->sum('amount'),
        (float)(new Query())->from('{{%giftvoucher_reservations}}')->where(['orderNumber' => $order->number, 'codeId' => $code->id])->sum('amount'),
        $balance($code),
    ], $codes);
    // The stored total, amount paid and paid status, which the order index and reports read, and what the order page says is owing.
    $totals = static function(Order $order) use ($load): array {
        $row = (new Query())->select(['totalPrice', 'totalPaid', 'paidStatus'])->from(CommerceTable::ORDERS)->where(['id' => $order->id])->one();

        return [(float)$row['totalPrice'], (float)$row['totalPaid'], $row['paidStatus'], $load($order)->getOutstandingBalance()];
    };
    $storedDates = static fn(Order $order): array => array_map(static fn(string $column): bool => (bool)(new Query())->select($column)->from(CommerceTable::ORDERS)->where(['id' => $order->id])->scalar(), property_exists($order, 'dateFirstPaid') ? ['datePaid', 'dateFirstPaid', 'dateAuthorized'] : ['datePaid', 'dateAuthorized']);

    // An order page that was open during a return.
    $code = $newCode(100);
    $order = $complete([$code]);
    check('Checkout: the code is charged', [$ledger($order, $code), $totals($order)], [[[-100.0, 100.0, 100.0, 0.0]], [0.0, 0.0, 'paid', 0.0]]);
    $page = $openPage($order);
    $setQty($order, 1);
    check('Return: the unused value goes back', [$ledger($order, $code), $totals($order)], [[[-50.0, 50.0, 50.0, 50.0]], [0.0, 0.0, 'paid', 0.0]]);
    $savePage($order, $page);
    check('Old page: the voucher stays at what the code was charged', $ledger($order, $code), [[-50.0, 50.0, 50.0, 50.0]]);
    check('Old page: the rest is owing', $totals($order), [50.0, 0.0, 'unpaid', 50.0]);
    $savePage($order, $page);
    check('Old page saved again: nothing changes', [$ledger($order, $code), $totals($order)], [[[-50.0, 50.0, 50.0, 50.0]], [50.0, 0.0, 'unpaid', 50.0]]);
    check('Old page: the customer can pay the rest', [$pay($order), $ledger($order, $code), $totals($order)], [null, [[-50.0, 50.0, 50.0, 50.0]], [50.0, 50.0, 'paid', 0.0]]);

    // A refund doesn't change the voucher.
    foreach ($commerce->getTransactions()->getAllTopLevelTransactionsByOrderId($order->id) as $payment) {
        $commerce->getPayments()->refundTransaction($payment, 20);
    }

    check('Refund: the voucher stays the same', [$ledger($order, $code), $totals($order)], [[[-50.0, 50.0, 50.0, 50.0]], [50.0, 30.0, 'partial', 20.0]]);

    $firstCode = $newCode(60);
    $secondCode = $newCode(40);
    $order = $complete([$firstCode, $secondCode]);
    $page = $openPage($order);
    $setQty($order, 1);
    $savePage($order, $page);
    check('Two codes: each stays at what it was charged', $ledger($order, $firstCode, $secondCode), [[-50.0, 50.0, 50.0, 10.0], [0.0, 0.0, 0.0, 40.0]]);
    check('Two codes: the rest is owing', $totals($order), [50.0, 0.0, 'unpaid', 50.0]);

    $code = $newCode(100);
    $order = $complete([$code]);
    $page = $openPage($order);
    $setQty($order, 1);
    $savePage($order, ['qty' => 3] + $page);
    check('Old page with a raised quantity: the voucher stays at what the code was charged', [$ledger($order, $code), $totals($order)], [[[-50.0, 50.0, 50.0, 50.0]], [100.0, 0.0, 'unpaid', 100.0]]);
    check('Old page with a raised quantity: the customer can pay the rest', [$pay($order), $totals($order)], [null, [100.0, 100.0, 'paid', 0.0]]);

    $code = $newCode(100);
    $order = $complete([$code]);
    $page = $openPage($order);
    $setQty($order, 1);
    $otherOrder = $complete([$code], 1);
    $savePage($order, $page);
    check('Returned value already spent: the two orders use no more than the code had', [$ledger($order, $code), $ledger($otherOrder, $code)], [[[-50.0, 50.0, 50.0, 0.0]], [[-50.0, 50.0, 50.0, 0.0]]]);
    check('Returned value already spent: only the first order has anything owing', [$totals($order), $totals($otherOrder)], [[50.0, 0.0, 'unpaid', 50.0], [0.0, 0.0, 'paid', 0.0]]);

    // Staff without Manage codes post a masked code.
    $code = $newCode(100);
    $order = $complete([$code]);
    $page = $openPage($order);
    $setQty($order, 1);
    $page['adjustments'][0]['sourceSnapshot']['codeKey'] = $plugin->getCodeMasking()->maskCode($code->codeKey);
    // The full code is only put back for Commerce's order page.
    $originalController = Craft::$app->controller;
    Craft::$app->controller = (new ReflectionClass(OrdersController::class))->newInstanceWithoutConstructor();
    $order = $savePage($order, $page);
    Craft::$app->controller = $originalController;
    check('Old page with a masked code: the voucher stays at what the code was charged', [$ledger($order, $code), $totals($order)], [[[-50.0, 50.0, 50.0, 50.0]], [50.0, 0.0, 'unpaid', 50.0]]);
    check('Old page with a masked code: the full code is kept', $order->getAdjustments()[0]->sourceSnapshot['codeKey'], $code->codeKey);

    // Amounts set by hand.
    $code = $newCode(100);
    $order = $complete([$code]);
    $setQty($order, 1);
    $savePage($order, ['qty' => 2] + $setAmounts($openPage($order), [-100]));
    check('Set above what was redeemed: it’s lowered', [$ledger($order, $code), $totals($order)], [[[-50.0, 50.0, 50.0, 50.0]], [50.0, 0.0, 'unpaid', 50.0]]);
    $savePage($order, $setAmounts($openPage($order), [-30]));
    check('Set below what was redeemed: it’s kept, and the difference is returned', [$ledger($order, $code), $totals($order)], [[[-30.0, 30.0, 30.0, 70.0]], [70.0, 0.0, 'unpaid', 70.0]]);

    $code = $newCode(100);
    $order = $complete([$code]);
    $page = $setAmounts($openPage($order), [-60]);
    $page['adjustments'][] = ['id' => null, 'type' => 'shipping', 'name' => 'Restocking', 'description' => '', 'amount' => 10, 'included' => false, 'sourceSnapshot' => []];
    $savePage($order, ['qty' => 1] + $page);
    check('Restocking fee: an amount set in the same save is kept', [$ledger($order, $code), $totals($order)], [[[-60.0, 60.0, 60.0, 40.0]], [0.0, 0.0, 'paid', 0.0]]);

    $firstCode = $newCode(60);
    $secondCode = $newCode(40);
    $order = $complete([$firstCode, $secondCode]);
    $savePage($order, $setAmounts($openPage($order), [-40, -60]));
    check('One raised and one lowered: only the lowered one changes', [$ledger($order, $firstCode, $secondCode), $totals($order)], [[[-40.0, 40.0, 40.0, 20.0], [-40.0, 40.0, 40.0, 0.0]], [20.0, 0.0, 'unpaid', 20.0]]);

    // A payment for the rest of an order, which finishes after staff reduce it. Commerce before 5.7.9 can't always save
    // the older copy of an order that has been recalculated, so there the return is only made by hand, which keeps the
    // same adjustment.
    $returns = ['set by hand' => static fn(Order $order): Order => $savePage($order, ['qty' => 1] + $setAmounts($openPage($order), [-50]))];

    if (version_compare($commerce->getVersion(), '5.7.9', '>=')) {
        $returns['recalculated'] = static fn(Order $order): Order => $setQty($order, 1);
    }

    foreach ($returns as $name => $return) {
        $code = $newCode(100);
        $order = $setQty($complete([$code]), 3);
        $datesBefore = $storedDates($order);
        $during = null;
        $error = $duringPayment($order, static function() use (&$during, $order, $code, $return, $ledger): void {
            $return($order);
            $during = $ledger($order, $code);
        });
        check("Payment finishing after a return ($name): the value was returned during it", [$error, $during], [null, [[-50.0, 50.0, 50.0, 50.0]]]);
        check("Payment finishing after a return ($name): the voucher stays at what the code was charged", $ledger($order, $code), [[-50.0, 50.0, 50.0, 50.0]]);
        check("Payment finishing after a return ($name): the rest is owing", $totals($order), [100.0, 50.0, 'partial', 50.0]);
        check("Payment finishing after a return ($name): the order isn’t given a paid date", [$datesBefore, $storedDates($order)], [array_fill(0, count($datesBefore), false), array_fill(0, count($datesBefore), false)]);
        check("Payment finishing after a return ($name): the customer can pay the rest", [$pay($order), $totals($order), $storedDates($order)[0]], [null, [100.0, 100.0, 'paid', 0.0], true]);
    }

    // What the customer's own free checkout does. Unlike the orders above, this gives the order a paid date.
    $checkOut = static function(Code $code) use ($complete, $pay): Order {
        return $complete([$code], 2, static function(Order $order) use ($pay): void {
            if ($error = $pay($order)) {
                throw new RuntimeException($error);
            }
        });
    };
    $paidEvents = 0;
    Event::on(Order::class, Order::EVENT_AFTER_ORDER_PAID, static function() use (&$paidEvents): void {
        $paidEvents++;
    });

    $code = $newCode(100);
    $order = $checkOut($code);
    check('Free checkout: the order has a paid date', [$totals($order), $storedDates($order)[0]], [[0.0, 0.0, 'paid', 0.0], true]);
    $setQty($order, 3);
    $error = $duringPayment($order, static fn(): Order => $returns['set by hand']($order));
    check('Free checkout, then a payment finishing after a return: the rest is owing', [$error, $ledger($order, $code), $totals($order)], [null, [[-50.0, 50.0, 50.0, 50.0]], [100.0, 50.0, 'partial', 50.0]]);
    check('Free checkout, then a payment finishing after a return: the paid date is cleared', $storedDates($order)[0], false);

    // A webhook saves its payment once, on a copy of the order that was loaded before the return. Commerce saves the order
    // twice for a payment made on the site, and the second save corrects its dates anyway.
    $payOnceAfterReturn = static function(Order $order, string $type) use ($commerce, $load, $returns): void {
        $olderCopy = $load($order);
        $olderCopy->getLineItems();
        $olderCopy->getAdjustments();
        $returns['set by hand']($order);
        $payment = $commerce->getTransactions()->createTransaction($olderCopy, null, $type);
        $payment->status = 'success';
        $commerce->getTransactions()->saveTransaction($payment);
    };
    $code = $newCode(100);
    $order = $setQty($checkOut($code), 3);
    $payOnceAfterReturn($order, 'purchase');
    check('Payment saved once after a return: the rest is owing', [$ledger($order, $code), $totals($order)], [[[-50.0, 50.0, 50.0, 50.0]], [100.0, 50.0, 'partial', 50.0]]);
    check('Payment saved once after a return: the paid date is cleared', $storedDates($order)[0], false);
    $paidEvents = 0;
    check('Payment saved once after a return: paying the rest raises Commerce’s paid event', [$pay($order), $totals($order), $storedDates($order)[0], $paidEvents], [null, [100.0, 100.0, 'paid', 0.0], true, 1]);

    // The same for an order that has never been paid, and for a card that's only authorized, to be captured later.
    $code = $newCode(100);
    $order = $setQty($complete([$code]), 3);
    $payOnceAfterReturn($order, 'purchase');
    check('First payment saved once after a return: the order isn’t given a paid date', [$totals($order), array_filter($storedDates($order))], [[100.0, 50.0, 'partial', 50.0], []]);

    $code = $newCode(100);
    $order = $setQty($complete([$code]), 3);
    $payOnceAfterReturn($order, 'authorize');
    check('Authorized once after a return: the rest is owing', [$ledger($order, $code), $totals($order), $load($order)->getTotalAuthorized()], [[[-50.0, 50.0, 50.0, 50.0]], [100.0, 0.0, 'unpaid', 100.0], 50.0]);
    check('Authorized once after a return: the order isn’t given an authorized date', array_filter($storedDates($order)), []);

    // Commerce keeps an order's paid date when staff raise its total, so an old page doesn't clear it either.
    $code = $newCode(100);
    $order = $complete([$code]);
    Db::update(CommerceTable::ORDERS, ['datePaid' => Db::prepareDateForDb(new DateTime('-1 day'))], ['id' => $order->id]);
    $page = $openPage($order);
    $setQty($order, 1);
    $savePage($order, $page);
    check('Old page: a paid date the order already had is kept', [$totals($order), $storedDates($order)[0]], [[50.0, 0.0, 'unpaid', 50.0], true]);

    // An order that was already saved with more than its code was charged.
    $code = $newCode(100);
    $order = $complete([$code]);
    $setQty($order, 1);
    Db::update(CommerceTable::ORDERADJUSTMENTS, ['amount' => -100], ['orderId' => $order->id, 'type' => 'voucher']);
    Db::update('{{%commerce_lineitems}}', ['qty' => 2, 'subtotal' => 100, 'total' => 100], ['orderId' => $order->id]);
    $savePage($order, $openPage($order), static function(Order $order): void {
        $order->message = 'Unrelated change';
    });
    check('Already saved with more: an unrelated change leaves it alone', [$ledger($order, $code), $totals($order)], [[[-100.0, 50.0, 50.0, 50.0]], [0.0, 0.0, 'paid', 0.0]]);
    $setQty($order, 2);
    check('Already saved with more: recalculating corrects it', [$ledger($order, $code), $totals($order)], [[[-50.0, 50.0, 50.0, 50.0]], [50.0, 0.0, 'unpaid', 50.0]]);

    // Recalculating before 4.2.0 dropped the voucher from the order altogether.
    $code = $newCode(100);
    $order = $complete([$code]);
    $page = $openPage($order);
    Db::delete(CommerceTable::ORDERADJUSTMENTS, ['orderId' => $order->id, 'type' => 'voucher']);
    $savePage($order, $page);
    check('Dropped voucher: what was redeemed can be put back', [$ledger($order, $code), $totals($order)], [[[-100.0, 100.0, 100.0, 0.0]], [0.0, 0.0, 'paid', 0.0]]);

    // Holds that are waiting for a retry have to keep matching the order.
    foreach (['held', 'review'] as $status) {
        $code = $newCode(100);
        $order = $complete([$code]);
        $page = $openPage($order);
        $setQty($order, 1);
        Db::update('{{%giftvoucher_reservations}}', ['status' => $status], ['orderNumber' => $order->number]);
        $savePage($order, $page);
        check("Hold with the status $status: the voucher is left alone", $ledger($order, $code)[0][0], -100.0);
    }

    // A code that was swapped in later was never charged, and neither were some from before 4.0.20.
    $code = $newCode(100);
    $otherCode = $newCode(100);
    $order = $complete([$code]);
    $page = $setAmounts($openPage($order), [-80]);
    $page['adjustments'][0]['sourceSnapshot'] = array_merge($page['adjustments'][0]['sourceSnapshot'], ['id' => $otherCode->id, 'codeKey' => $otherCode->codeKey]);
    $savePage($order, $page);
    check('Swapped code: the new voucher is left alone and nothing is returned', $ledger($order, $code, $otherCode), [[0.0, 100.0, 100.0, 0.0], [-80.0, 0.0, 0.0, 100.0]]);

    $code = $newCode(100);
    $order = $complete([$code]);
    Db::delete('{{%giftvoucher_reservations}}', ['orderNumber' => $order->number]);
    $savePage($order, $setAmounts($openPage($order), [-120]));
    check('No hold: the voucher is left alone', $ledger($order, $code)[0][0], -120.0);
} finally {
    $plugin->set('codeStorage', $originalStorage);
    $transaction->rollBack();
}

exit($failures ? 1 : 0);
