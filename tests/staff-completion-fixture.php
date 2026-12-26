<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// Checks that staff get a message they can act on when a voucher hold stops them completing a customer's cart, that the order
// stays a cart until they do, and that nothing else which completes an order is affected.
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
use craft\commerce\base\AdjusterInterface;
use craft\commerce\controllers\OrdersController;
use craft\commerce\elements\Order;
use craft\commerce\gateways\Dummy;
use craft\commerce\models\OrderAdjustment;
use craft\commerce\models\Transaction;
use craft\commerce\records\Transaction as TransactionRecord;
use craft\commerce\services\OrderAdjustments;
use craft\db\Query;
use craft\elements\User;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\storage\Session;
use yii\base\Action;
use yii\base\Event;
use yii\web\ConflictHttpException;

$failures = 0;

function check(string $name, bool $condition): void
{
    global $failures;
    $failures += $condition ? 0 : 1;
    echo $name . ': ' . ($condition ? 'PASS' : 'FAIL') . "\n";
}

// Tax that's added after the vouchers, so they don't cover it.
class LateTax implements AdjusterInterface
{
    public static float $amount = 0;

    public function adjust(Order $order): array
    {
        return self::$amount ? [new OrderAdjustment(['type' => 'tax', 'name' => 'Late tax', 'amount' => self::$amount, 'orderId' => $order->id, 'sourceSnapshot' => []])] : [];
    }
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
    $event->types[] = LateTax::class;
});

$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $newCode = static function(float $amount) use ($voucherId): Code {
        $code = new Code(['voucherId' => $voucherId, 'codeKey' => 'STAFF-' . bin2hex(random_bytes(8)), 'originalAmount' => $amount, 'currentAmount' => $amount, 'enabled' => true]);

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
        $order = new Order(['number' => bin2hex(random_bytes(16)), 'storeId' => $commerce->getStores()->getPrimaryStore()->id, 'gatewayId' => $gateway->id, 'email' => 'staff-completion@example.test', 'suppressEmails' => true]);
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
    $hold = static fn(Order $order): array => (new Query())->select(['status', 'amount'])->from('{{%giftvoucher_reservations}}')->where(['orderNumber' => $order->number])->one() ?: ['status' => null, 'amount' => null];
    $balance = static fn(Code $code): float => (float)(new Query())->select('currentAmount')->from('{{%giftvoucher_codes}}')->where(['id' => $code->id])->scalar();
    $redeemed = static fn(Order $order): float => (float)(new Query())->from('{{%giftvoucher_redemptions}}')->where(['orderId' => $order->id])->sum('amount');
    $release = static function(Order $order) use ($plugin): void {
        $reservationId = (int)(new Query())->select('id')->from('{{%giftvoucher_reservations}}')->where(['orderNumber' => $order->number])->scalar();
        $plugin->getReservations()->releaseReservation($reservationId, 'Released manually from the control panel.');
    };
    // The controller Commerce runs for its order page, without the permission checks that need a signed-in user.
    $ordersController = new class('orders', $commerce) extends OrdersController {
        public function init(): void
        {
        }
    };
    $ordersController->action = new Action('save', $ordersController);
    // What Mark as completed does after it saves the cart. Returns what stopped it, if anything did.
    $staffComplete = static function(Order $order, ?User $staff = null) use ($app, $load, $ordersController): ?Throwable {
        $app->controller = $ordersController;
        $app->getUser()->setIdentity($staff);

        try {
            $load($order)->markAsComplete();
        } catch (Throwable $e) {
            // Commerce keeps this lock until the request ends when a listener throws.
            $app->getMutex()->release('orderComplete:' . $order->id);

            return $e;
        } finally {
            $app->controller = null;
            $app->getUser()->setIdentity(null);
        }

        return null;
    };
    $admin = new User(['admin' => true]);
    $refused = static fn(?Throwable $error, string $codeKey): bool => $error instanceof ConflictHttpException && str_contains($error->getMessage(), "($codeKey)") && str_contains($error->getMessage(), 'release the hold');

    // The code is only in the customer's session, so saving the cart as staff removes its discount.
    $code = $newCode(60);
    $order = $newCart($code, 100);
    $sendOffSite($order);
    $order = $changeCart($order, null, 100);
    check('Unfinished payment: staff get a message with the code', $refused($staffComplete($order, $admin), $code->codeKey));
    check('Unfinished payment: staff without permission to manage codes only see the end of it', $refused($staffComplete($order), $plugin->getCodeMasking()->maskCode($code->codeKey)));
    $adminError = (string)$staffComplete($order, $admin)?->getMessage();
    $staffError = (string)$staffComplete($order)?->getMessage();
    check('Unfinished payment: only staff who can release the hold are told to do it themselves', str_contains($adminError, 'release the hold') && !str_contains($adminError, 'ask someone') && str_contains($staffError, 'ask someone who can manage gift voucher codes'));
    check('Unfinished payment: the order stays a cart with its value held', !$load($order)->isCompleted && $hold($order) == ['status' => 'held', 'amount' => 60]);
    $order = $changeCart($order, $code, 100);
    check('Unfinished payment, code added again: the order completes and the value is redeemed', $staffComplete($order) === null && $load($order)->isCompleted && $redeemed($order) === 60.0 && $balance($code) === 0.0);

    $code = $newCode(60);
    $order = $newCart($code, 100);
    $sendOffSite($order);
    $order = $changeCart($order, null, 100);
    $release($order);
    check('Unfinished payment, hold released: the order completes at full price', $staffComplete($order) === null && $load($order)->isCompleted && $load($order)->getTotalPrice() === 100.0 && $balance($code) === 60.0);

    // A failed transaction without a gateway's answer.
    $code = $newCode(60);
    $order = $newCart($code, 100);
    $plugin->getReservations()->reserveOrder($order, true);
    $payment = $commerce->getTransactions()->createTransaction($order, null, TransactionRecord::TYPE_PURCHASE);
    $payment->status = TransactionRecord::STATUS_FAILED;
    $payment->message = 'Connection timed out.';
    $commerce->getTransactions()->saveTransaction($payment);
    $order = $changeCart($order, null, 100);
    check('Payment with an unknown result: staff get a message with the code', $refused($staffComplete($order, $admin), $code->codeKey));
    check('Payment with an unknown result: the order stays a cart with its hold in review', !$load($order)->isCompleted && $hold($order) == ['status' => 'review', 'amount' => 60]);

    // These completed before.
    $code = $newCode(60);
    $order = $newCart($code, 100);
    check('Voucher still on the cart, no payment: the order completes and the value is redeemed', $staffComplete($order) === null && $load($order)->isCompleted && $redeemed($order) === 60.0);

    $order = $newCart(null, 100);
    $sendOffSite($order);
    check('No voucher, unfinished payment: the order completes', $staffComplete($order) === null && $load($order)->isCompleted);

    // The payment goes through, but another plugin's error stops the order completing.
    $approveWithoutCompleting = static function(Transaction $payment) use ($app, $approve): void {
        Event::on(Order::class, Order::EVENT_BEFORE_COMPLETE_ORDER, $break = static function(): void {
            throw new RuntimeException('Broken by another plugin.');
        });
        $approve($payment);
        Event::off(Order::class, Order::EVENT_BEFORE_COMPLETE_ORDER, $break);
        // Commerce keeps this lock until the request ends when a listener throws.
        $app->getMutex()->release('orderComplete:' . $payment->orderId);
    };

    // Commerce leaves this cart set not to recalculate, so saving it as staff keeps the customer's discount.
    $code = $newCode(60);
    $order = $newCart($code, 100);
    $approveWithoutCompleting($sendOffSite($order));
    $order = $load($order);
    check('Payment taken, cart not opened again: Commerce doesn’t recalculate it', !$order->isCompleted && $order->getRecalculationMode() === Order::RECALCULATION_MODE_NONE);
    $storage->keys = [];

    if (!Craft::$app->getElements()->saveElement($order)) {
        throw new RuntimeException(json_encode($order->getErrors()));
    }

    check('Payment taken, cart not opened again: the order completes and the value is redeemed', $staffComplete($order) === null && $load($order)->isCompleted && !$load($order)->hasOutstandingBalance() && $redeemed($order) === 60.0 && $balance($code) === 0.0);

    // The customer opened their cart again, which makes Commerce recalculate it. `$changeCart()` sets that mode itself, so this
    // doesn't cover adding a code while the cart is still set not to recalculate.
    $code = $newCode(60);
    $order = $newCart($code, 100);
    $approveWithoutCompleting($sendOffSite($order));
    $order = $changeCart($order, null, 100);
    check('Payment taken, voucher dropped: staff get a message with the code', $order->getTotalPaid() === 40.0 && $refused($staffComplete($order, $admin), $code->codeKey));
    check('Payment taken, voucher dropped: the order stays a cart with its value held', !$load($order)->isCompleted && $hold($order) == ['status' => 'held', 'amount' => 60]);
    $order = $changeCart($order, $code, 100);
    check('Payment taken, code added again: the order completes with nothing owing', $staffComplete($order) === null && $load($order)->isCompleted && !$load($order)->hasOutstandingBalance() && $redeemed($order) === 60.0 && $balance($code) === 0.0);

    // The voucher is still on these, so completing them fits the hold to the discount.
    $code = $newCode(60);
    $order = $newCart($code, 100);
    $approveWithoutCompleting($sendOffSite($order));
    $order = $changeCart($order, $code, 50);
    check('Payment taken, smaller discount: the order completes and redeems what it uses', $staffComplete($order) === null && $load($order)->isCompleted && $redeemed($order) === 50.0 && $balance($code) === 10.0);

    // The code covers this cart, as it does when a customer only pays tax or shipping, so set the amount being paid.
    $code = $newCode(100);
    $order = $newCart($code, 50);
    $approveWithoutCompleting($sendOffSite($order, 5));
    $order = $changeCart($order, $code, 120);
    check('Payment taken, larger discount: the order completes and redeems what it uses', $order->hasOutstandingBalance() && $staffComplete($order) === null && $load($order)->isCompleted && $redeemed($order) === 100.0 && $balance($code) === 0.0);

    // Staff add back only one of the customer's two codes.
    $code = $newCode(30);
    $otherCode = $newCode(20);
    $order = $newCart($code, 100);
    $storage->keys = [$code->codeKey, $otherCode->codeKey];
    $order->setRecalculationMode(Order::RECALCULATION_MODE_ADJUSTMENTS_ONLY);

    if (!Craft::$app->getElements()->saveElement($order)) {
        throw new RuntimeException(json_encode($order->getErrors()));
    }

    $order = $load($order);
    $approveWithoutCompleting($sendOffSite($order));
    $order = $changeCart($order, $code, 100);
    check('Payment taken, one of two codes missing: staff get a message with only that code', $order->getTotalPaid() === 50.0 && $refused($staffComplete($order, $admin), $otherCode->codeKey));

    // Both codes are used, and the customer only pays the tax. They pay off-site, then their cart gets smaller.
    $code = $newCode(60);
    $otherCode = $newCode(50);
    LateTax::$amount = 10;
    $order = $newCart(null, 100);
    $storage->keys = [$code->codeKey, $otherCode->codeKey];
    $order->setRecalculationMode(Order::RECALCULATION_MODE_ADJUSTMENTS_ONLY);

    if (!Craft::$app->getElements()->saveElement($order)) {
        throw new RuntimeException(json_encode($order->getErrors()));
    }

    $order = $load($order);
    $approveWithoutCompleting($sendOffSite($order));
    $order = $load($order);

    foreach ($order->getLineItems() as $item) {
        $item->setPrice(50);
        $item->setPromotionalPrice(null);
    }

    LateTax::$amount = 20;
    $order->setRecalculationMode(Order::RECALCULATION_MODE_ADJUSTMENTS_ONLY);

    if (!Craft::$app->getElements()->saveElement($order)) {
        throw new RuntimeException(json_encode($order->getErrors()));
    }

    check('Payment taken, second code no longer needed: it’s still on the order and tax is owing', count(array_filter($load($order)->getAdjustments(), static fn($adjustment): bool => $adjustment->type === 'voucher')) === 2 && $load($order)->hasOutstandingBalance());
    check('Payment taken, second code no longer needed: the order completes and only the first is redeemed', $staffComplete($order) === null && $load($order)->isCompleted && $redeemed($order) === 50.0 && $balance($code) === 10.0 && $balance($otherCode) === 50.0);
    check('Payment taken, second code no longer needed: nothing is still held', $plugin->getReservations()->getHeldAmount($code->id) === 0.0 && $plugin->getReservations()->getHeldAmount($otherCode->id) === 0.0);
    LateTax::$amount = 0;

    // A smaller cart that the voucher covers doesn't lose anything.
    $code = $newCode(100);
    $order = $newCart($code, 120);
    $sendOffSite($order);
    $order = $changeCart($order, $code, 80);
    check('Smaller cart the voucher covers: the order completes', $staffComplete($order) === null && $load($order)->isCompleted && $redeemed($order) === 80.0 && $balance($code) === 20.0);

    // Both codes are used, and the customer only pays the tax. They pay off-site, then their cart gets smaller.
    $code = $newCode(60);
    $otherCode = $newCode(50);
    LateTax::$amount = 10;
    $order = $newCart(null, 100);
    $storage->keys = [$code->codeKey, $otherCode->codeKey];
    $order->setRecalculationMode(Order::RECALCULATION_MODE_ADJUSTMENTS_ONLY);

    if (!Craft::$app->getElements()->saveElement($order)) {
        throw new RuntimeException(json_encode($order->getErrors()));
    }

    $order = $load($order);
    $sendOffSite($order);
    $order = $load($order);

    foreach ($order->getLineItems() as $item) {
        $item->setPrice(50);
        $item->setPromotionalPrice(null);
    }

    LateTax::$amount = 5;
    $order->setRecalculationMode(Order::RECALCULATION_MODE_ADJUSTMENTS_ONLY);

    if (!Craft::$app->getElements()->saveElement($order)) {
        throw new RuntimeException(json_encode($order->getErrors()));
    }

    check('Unfinished payment, second code no longer needed: it’s still on the order and tax is owing', count(array_filter($load($order)->getAdjustments(), static fn($adjustment): bool => $adjustment->type === 'voucher')) === 2 && $load($order)->hasOutstandingBalance());
    check('Unfinished payment, second code no longer needed: the order completes and only the first is redeemed', $staffComplete($order) === null && $load($order)->isCompleted && $redeemed($order) === 50.0 && $balance($code) === 10.0 && $balance($otherCode) === 50.0);
    check('Unfinished payment, second code no longer needed: nothing is still held', $plugin->getReservations()->getHeldAmount($code->id) === 0.0 && $plugin->getReservations()->getHeldAmount($otherCode->id) === 0.0);
    LateTax::$amount = 0;

    // Nothing is waiting on this hold, because the gateway was never contacted.
    $code = $newCode(60);
    $order = $newCart($code, 100);
    $plugin->getReservations()->reserveOrder($order, true);
    $order = $changeCart($order, null, 100);
    check('Payment that never reached the gateway: the order completes and the hold is released', $staffComplete($order) === null && $load($order)->isCompleted && $hold($order)['status'] === 'released' && $balance($code) === 60.0);

    // The customer finishes their payment after staff were refused, which the gateway's webhook reports.
    $code = $newCode(60);
    $order = $newCart($code, 100);
    $payment = $sendOffSite($order);
    $order = $changeCart($order, null, 100);
    $staffComplete($order);
    $error = $approve($payment);
    check('Payment approved after staff were refused: the order completes (' . ($error ?? 'no error') . ')', $load($order)->isCompleted && $hold($order)['status'] === 'released');

    // A customer who removed their code, or a site's own script, isn't using the order page.
    $code = $newCode(60);
    $order = $newCart($code, 100);
    $sendOffSite($order);
    $order = $changeCart($order, null, 100);
    check('Not completed from the order page: the order completes', $order->markAsComplete() && $load($order)->isCompleted && $hold($order)['status'] === 'released');
} finally {
    $app->controller = null;
    $plugin->set('codeStorage', $originalStorage);
    $transaction->rollBack();
}

exit($failures ? 1 : 0);
