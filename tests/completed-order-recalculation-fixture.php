<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
// Checks that recalculating a completed order keeps the voucher value it redeemed at checkout, after code storage
// has been cleared, as the control panel's "Recalculate order" does, and that saving a reduced order returns the value
// it no longer uses to the code.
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
use craft\commerce\gateways\Dummy;
use craft\commerce\models\OrderAdjustment;
use craft\commerce\models\payments\DummyPaymentForm;
use craft\commerce\services\OrderAdjustments;
use craft\db\Query;
use craft\helpers\Db;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\records\Reservation;
use verbb\giftvoucher\storage\Session;
use yii\base\Event;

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

// The site's own tax rates would change the totals checked below.
Event::on(OrderAdjustments::class, OrderAdjustments::EVENT_REGISTER_ORDER_ADJUSTERS, static function($event): void {
    $event->types = array_values(array_filter($event->types, static fn(string $type): bool => !is_a($type, Tax::class, true)));
});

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

    // Saving a reduced order returns the value it no longer uses. Previewing it above changed nothing.
    $save = static function(Order $order): Order {
        if (!Craft::$app->getElements()->saveElement($order)) {
            throw new RuntimeException(json_encode($order->getErrors()));
        }

        return Order::find()->id($order->id)->one();
    };
    $redeemed = static fn(Order $order): float => (float)(new Query())->from('{{%giftvoucher_redemptions}}')->where(['orderId' => $order->id])->sum('amount');
    $reserved = static fn(Order $order): float => (float)(new Query())->from('{{%giftvoucher_reservations}}')->where(['orderNumber' => $order->number])->sum('amount');
    $ledger = static fn(Order $order, Code $code): array => [$voucherTotal($order), $redeemed($order), $reserved($order), $balance($code)];
    $complete = static function(array $codes, float $price) use ($newOrder): Order {
        $order = $newOrder($codes, $price);
        $order->markAsComplete();

        return Order::find()->id($order->id)->one();
    };
    // Add an amount the voucher doesn't cover, as staff can by editing an order's adjustments.
    $addCharge = static function(Order $order, float $amount) use ($save): Order {
        $charge = new OrderAdjustment(['type' => 'shipping', 'name' => 'Charge', 'description' => '', 'amount' => $amount, 'included' => false, 'sourceSnapshot' => []]);
        $charge->setOrder($order);
        $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
        $order->setAdjustments([...$order->getAdjustments(), $charge]);

        return $save($order);
    };

    $code = $newCode(20);
    $order = $complete([$code], 15.13);
    check('Return: the code is debited at checkout', $ledger($order, $code) === [-15.13, 15.13, 15.13, 4.87]);
    $recalculate($order, 7.57);
    check('Return: recalculating without saving returns nothing', $ledger($order, $code) === [-15.13, 15.13, 15.13, 4.87]);
    $order = $save($recalculate($order, 7.57));
    check('Return: saving the reduced order returns the difference', $ledger($order, $code) === [-7.57, 7.57, 7.57, 12.43]);
    $order = $save($recalculate($order, 7.57));
    check('Return: saving it again returns nothing more', $ledger($order, $code) === [-7.57, 7.57, 7.57, 12.43]);
    $order = $addCharge($order, 10);
    $pay($order);
    check('Return: a later payment is accepted without debiting the code', $order->getOutstandingBalance() === 0.0 && $balance($code) === 12.43 && $redeemed($order) === 7.57);
    $order = $save($recalculate($order, 15.13));
    check('Return: raising the order again does not debit the code', $ledger($order, $code) === [-7.57, 7.57, 7.57, 12.43]);
    $order = $save($recalculate($order, 0));
    check('Return: an order reduced to nothing returns everything', $ledger($order, $code) === [0.0, 0.0, 0.0, 20.0]);

    // The second code only covers what the first leaves, so its value is returned first.
    $firstCode = $newCode(10);
    $secondCode = $newCode(10);
    $order = $save($recalculate($complete([$firstCode, $secondCode], 18), 12));
    check('Two codes: only the unused value is returned', $voucherTotal($order) === -12.0 && $balance($firstCode) === 0.0 && $balance($secondCode) === 8.0);

    // A listener saving the order again partway through must not hide or repeat the change.
    $code = $newCode(20);
    $order = $complete([$code], 15);
    $nested = false;
    $resave = static function($event) use (&$nested): void {
        if (!$nested) {
            $nested = true;
            Craft::$app->getElements()->saveElement($event->sender);
        }
    };

    foreach ([Order::EVENT_BEFORE_SAVE, Order::EVENT_AFTER_SAVE] as $i => $eventName) {
        $nested = false;
        // Run ahead of the plugin's own handler.
        Event::on(Order::class, $eventName, $resave, null, false);
        $order = $save($recalculate($order, 10 - $i * 5));
        Event::off(Order::class, $eventName, $resave);
        check("Nested save ($eventName): the difference is returned once", $nested && $balance($code) === 10.0 + $i * 5);
    }

    // Orders reduced on 4.2.0 kept their full redemption.
    $reduceWithoutReturn = static function(Order $order, float $amount): Order {
        Db::update('{{%commerce_orderadjustments}}', ['amount' => $amount], ['orderId' => $order->id, 'type' => 'voucher']);

        return Order::find()->id($order->id)->one();
    };
    $code = $newCode(20);
    $order = $reduceWithoutReturn($complete([$code], 15), -5);
    $order = $addCharge($order, 10);
    check('Reduced earlier: an unrelated save returns nothing', $ledger($order, $code) === [-5.0, 15.0, 15.0, 5.0]);
    $pay($order);
    check('Reduced earlier: a later payment is accepted', $balance($code) === 5.0 && $redeemed($order) === 15.0);
    $order = $save($recalculate($order, 5));
    check('Reduced earlier: recalculating returns the difference', $ledger($order, $code) === [-5.0, 5.0, 5.0, 15.0]);

    // Recalculating before 4.2.0 dropped the voucher from the order altogether.
    $code = $newCode(20);
    $order = $complete([$code], 15);
    Db::delete('{{%commerce_orderadjustments}}', ['orderId' => $order->id, 'type' => 'voucher']);
    $order = Order::find()->id($order->id)->one();
    $order->message = 'Unrelated change';
    $order = $save($order);
    check('Dropped voucher: an unrelated save returns nothing', $ledger($order, $code) === [0.0, 15.0, 15.0, 5.0]);
    $order = $save($recalculate($order));
    check('Dropped voucher: recalculating restores it without returning value', $ledger($order, $code) === [-15.0, 15.0, 15.0, 5.0]);

    // Code storage can still have an order's codes, as a webhook that completes it can't clear the customer's session. The
    // order keeps what it redeemed, however much its codes have left.
    foreach (['nothing' => [15, 0.0], 'less than was redeemed' => [20, 5.0], 'plenty' => [100, 85.0]] as $left => [$amount, $expectedBalance]) {
        $storedCode = $newCode($amount);
        $storedOrder = $complete([$storedCode], 15);

        foreach (['first', 'second'] as $time) {
            $storage->keys = [$storedCode->codeKey];
            $storedOrder = $save($recalculate($storedOrder));
            check("Stored code with $left left: the $time recalculation changes nothing", $ledger($storedOrder, $storedCode) === [-15.0, 15.0, 15.0, $expectedBalance]);
        }

        $storage->keys = [$storedCode->codeKey];
        $storedOrder = $save($recalculate($storedOrder, 40));
        check("Stored code with $left left: raising the order takes no more from it", $ledger($storedOrder, $storedCode) === [-15.0, 15.0, 15.0, $expectedBalance]);
        $storage->keys = [$storedCode->codeKey];
        $storedOrder = $save($recalculate($storedOrder, 10));
        check("Stored code with $left left: reducing the order returns the difference once", $ledger($storedOrder, $storedCode) === [-10.0, 10.0, 10.0, $expectedBalance + 5]);
    }

    // A module can save the order from this event, before the plugin holds any value for it. Commerce recalculates it then.
    $saveOrder = static function(Event $event): void {
        $event->sender->setRecalculationMode(Order::RECALCULATION_MODE_ADJUSTMENTS_ONLY);

        if (!Craft::$app->getElements()->saveElement($event->sender, false)) {
            throw new RuntimeException(json_encode($event->sender->getErrors()));
        }
    };
    $completingCode = $newCode(20);
    Event::on(Order::class, Order::EVENT_BEFORE_COMPLETE_ORDER, $saveOrder, append: false);
    $completingOrder = $complete([$completingCode], 15);
    Event::off(Order::class, Order::EVENT_BEFORE_COMPLETE_ORDER, $saveOrder);
    check('Saved while completing: the voucher stays and the code is debited', $completingOrder->isCompleted && $ledger($completingOrder, $completingCode) === [-15.0, 15.0, 15.0, 5.0]);

    // A code added after completion is never debited, so it can't replace the original.
    $otherCode = $newCode(20);
    $storage->keys = [$otherCode->codeKey];
    $order = $save($recalculate($order));
    $storage->keys = [];
    check('Another stored code: the order keeps its own voucher', $ledger($order, $code) === [-15.0, 15.0, 15.0, 5.0] && $balance($otherCode) === 20.0);

    // Staff can still swap the code by editing the order's adjustments, so the original's value must stay redeemed.
    $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
    $swapped = new OrderAdjustment(['type' => 'voucher', 'name' => 'Swapped', 'description' => '', 'amount' => -15, 'included' => false, 'sourceSnapshot' => ['id' => $otherCode->id, 'codeKey' => $otherCode->codeKey]]);
    $swapped->setOrder($order);
    $order->setAdjustments([$swapped]);
    $order = $save($order);
    check('Swapped code: the original value is not returned', $balance($code) === 5.0 && $balance($otherCode) === 20.0 && $redeemed($order) === 15.0);

    // Orders redeemed before 4.0.20 can have several redemptions sharing one reservation.
    $code = $newCode(20);
    $order = $complete([$code], 15);
    Db::update('{{%giftvoucher_redemptions}}', ['amount' => 5], ['orderId' => $order->id]);
    Db::insert('{{%giftvoucher_redemptions}}', ['codeId' => $code->id, 'orderId' => $order->id, 'amount' => 10]);
    $order = $save($recalculate($order, 7));
    check('Several redemptions: together they match the order', $ledger($order, $code) === [-7.0, 7.0, 7.0, 13.0]);

    // If the redemption can't be updated, nothing is returned and the order still saves.
    $code = $newCode(20);
    $order = $complete([$code], 15);
    Db::delete('{{%giftvoucher_redemptions}}', ['orderId' => $order->id]);
    $order = $save($recalculate($order, 5));
    check('Missing redemption: the order saves and the code is unchanged', $voucherTotal($order) === -5.0 && $balance($code) === 5.0 && $reserved($order) === 15.0);

    // Permanently deleting a code deletes its reservation too, but the order did redeem its value.
    $purge = static function(Code $code): void {
        // PostgreSQL refuses this when the rows were made in the same transaction, as they are here. Deleting does the same.
        Db::update('{{%giftvoucher_redemptions}}', ['reservationId' => null], ['codeId' => $code->id]);

        if (!Craft::$app->getElements()->deleteElement($code, true)) {
            throw new RuntimeException(json_encode($code->getErrors()));
        }
    };
    $descriptions = static fn(Order $order): array => array_values(array_map(static fn($a): array => [$a->name, $a->description, $a->sourceSnapshot['codeKey']], array_filter($order->getAdjustments(), static fn($a): bool => $a->type === 'voucher')));
    $code = $newCode(30);
    $order = $complete([$code], 100);
    $description = $descriptions($order);
    $purge($code);
    $order = $save($recalculate($order));
    check('Deleted code: recalculating keeps its voucher', $voucherTotal($order) === -30.0 && $order->getTotalPrice() === 70.0 && $descriptions($order) === $description);
    $order = $save($recalculate($order));
    check('Deleted code: recalculating again keeps it too', $voucherTotal($order) === -30.0);
    $pay($order);
    check('Deleted code: a later payment is accepted', $order->getOutstandingBalance() === 0.0);
    $order = $save($recalculate($order, 20));
    check('Deleted code: a reduced order is not taken below zero', $voucherTotal($order) === -20.0 && $order->getTotalPrice() === 0.0);
    $order = $save($recalculate($order, 100));
    check('Deleted code: raising the order uses no more than it redeemed', $voucherTotal($order) === -30.0 && $redeemed($order) === 30.0);

    $code = $newCode(30);
    $otherCode = $newCode(20);
    $order = $complete([$code, $otherCode], 100);
    $purge($code);
    $order = $save($recalculate($order, 40));
    check('One of two codes deleted: the other gets back what the order no longer uses', $voucherTotal($order) === -40.0 && $balance($otherCode) === 10.0 && $reserved($order) === 10.0);
    $order = $save($recalculate($order, 100));
    check('One of two codes deleted: raising the order again debits nothing', $voucherTotal($order) === -40.0 && $balance($otherCode) === 10.0);

    $amounts = static fn(Order $order): array => array_reduce($order->getAdjustmentsByType('voucher'), static fn(array $amounts, $a): array => $amounts + [$a->sourceSnapshot['codeKey'] => (float)$a->amount], []);
    $code = $newCode(30);
    $otherCode = $newCode(20);
    $order = $complete([$code, $otherCode], 100);
    $purge($otherCode);
    $order = $save($recalculate($order, 40));
    check('Second of two codes deleted: its value is used first and the other gets the rest back', $amounts($order) == [$otherCode->codeKey => -20.0, $code->codeKey => -20.0] && $balance($code) === 10.0 && $reserved($order) === 20.0);

    // A saved voucher for a deleted code only counts as far as the order redeemed it.
    $code = $newCode(30);
    $order = $complete([$code], 100);
    $purge($code);
    $plugin->getReservations()->reserveOrder($order);
    check('Deleted code: what was redeemed is accepted', true);
    Db::update('{{%commerce_orderadjustments}}', ['amount' => -90], ['orderId' => $order->id, 'type' => 'voucher']);
    $refused = false;

    try {
        $plugin->getReservations()->reserveOrder(Order::find()->id($order->id)->one());
    } catch (RuntimeException) {
        $refused = true;
    }

    check('Deleted code: more than was redeemed is refused', $refused);

    // A cart can't use a code that no longer exists.
    $code = $newCode(30);
    $cart = $newOrder([$code], 100);
    $purge($code);
    $refused = false;

    try {
        $plugin->getReservations()->reserveOrder($cart);
    } catch (RuntimeException) {
        $refused = true;
    }

    check('Deleted code: an open cart is still refused', $refused);
} finally {
    $plugin->set('codeStorage', $originalStorage);
    $transaction->rollBack();
}
