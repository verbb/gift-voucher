<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// Checks that an off-site payment a gateway only reports as declined from its webhook releases the voucher value, unless
// another payment on the order still needs it.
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
use craft\commerce\errors\PaymentException;
use craft\commerce\gateways\Dummy;
use craft\commerce\models\Transaction;
use craft\commerce\models\payments\DummyPaymentForm;
use craft\commerce\records\Transaction as TransactionRecord;
use craft\db\Query;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\storage\Session;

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

$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $newCart = static function() use ($commerce, $gateway, $storage, $voucherId, $purchasableId): Order {
        $code = new Code(['voucherId' => $voucherId, 'codeKey' => 'WEBHOOK-' . bin2hex(random_bytes(8)), 'originalAmount' => 20, 'currentAmount' => 20, 'enabled' => true]);

        if (!Craft::$app->getElements()->saveElement($code)) {
            throw new RuntimeException(json_encode($code->getErrors()));
        }

        $storage->keys = [$code->codeKey];
        $order = new Order(['number' => bin2hex(random_bytes(16)), 'storeId' => $commerce->getStores()->getPrimaryStore()->id, 'gatewayId' => $gateway->id, 'email' => 'webhook-declined-payment@example.test', 'suppressEmails' => true]);
        $item = $commerce->getLineItems()->create($order, ['purchasableId' => $purchasableId]);
        $item->setPrice(50);
        $item->setPromotionalPrice(null);
        $order->setRecalculationMode(Order::RECALCULATION_MODE_ADJUSTMENTS_ONLY);
        $order->addLineItem($item);

        if (!Craft::$app->getElements()->saveElement($order)) {
            throw new RuntimeException(json_encode($order->getErrors()));
        }

        return Order::find()->id($order->id)->one();
    };
    // Returns null when the payment went through, or the message the customer gets.
    $pay = static function(Order $order, string $number) use ($commerce): ?string {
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
    // What Gift Voucher does when a payment starts, before Commerce creates its transaction.
    $claim = static function(Order $order) use ($plugin): void {
        try {
            $plugin->getReservations()->reserveOrder($order, true);
        } catch (RuntimeException $e) {
            check('Another payment can start (' . $e->getMessage() . ')', false);
        }
    };
    // What Commerce saves when a gateway answers with a redirect, and the customer is sent to it.
    $sendOffSite = static function(Order $order) use ($commerce, $claim): Transaction {
        $claim($order);
        $payment = $commerce->getTransactions()->createTransaction($order, null, TransactionRecord::TYPE_PURCHASE);
        $payment->status = TransactionRecord::STATUS_REDIRECT;
        $commerce->getTransactions()->saveTransaction($payment);

        return $payment;
    };
    // What a gateway's webhook saves in its own request, without Commerce completing the payment.
    $webhook = static function(Transaction $payment, string $status, ?string $type = null) use ($commerce): void {
        $child = $commerce->getTransactions()->createTransaction(null, $commerce->getTransactions()->getTransactionByHash($payment->hash), $type);
        $child->status = $status;
        $commerce->getTransactions()->saveTransaction($child);
    };
    $hold = static fn(Order $order): array => (new Query())->select(['status', 'transactionHash'])->from('{{%giftvoucher_reservations}}')->where(['orderNumber' => $order->number])->one() ?: [];
    $load = static fn(Order $order): Order => Order::find()->id($order->id)->status(null)->one();
    $good = '4242424242424242';
    $failed = TransactionRecord::STATUS_FAILED;

    $order = $newCart();
    $webhook($sendOffSite($order), $failed);
    check('Declined by webhook: the hold is released', $hold($order)['status'] === 'released');
    check('Declined by webhook: a card is accepted', $pay($order, $good) === null && $hold($order)['status'] === 'spent');

    $order = $newCart();
    $first = $sendOffSite($order);
    $second = $sendOffSite($order);
    $webhook($first, $failed);
    check('Two off-site attempts, the first declined: the value stays held for the second', $hold($order) === ['status' => 'held', 'transactionHash' => $second->hash]);
    $webhook($second, $failed);
    check('Two off-site attempts, both declined: the hold is released', $hold($order)['status'] === 'released');

    $order = $newCart();
    $first = $sendOffSite($order);
    $second = $sendOffSite($order);
    $webhook($second, $failed);
    check('Two off-site attempts, the second declined: the value stays held for the first', $hold($order) === ['status' => 'held', 'transactionHash' => $first->hash]);
    $webhook($first, TransactionRecord::STATUS_SUCCESS);
    check('Two off-site attempts, the first paid: the order completes and the value is spent', $load($order)->isCompleted && $hold($order)['status'] === 'spent');

    // The webhook arrives while a card payment is with the gateway, before Commerce has saved it.
    $order = $newCart();
    $offSite = $sendOffSite($order);
    $claim($order);
    $payment = $commerce->getTransactions()->createTransaction($order, null, TransactionRecord::TYPE_PURCHASE);
    // An update that isn't a result for the open payment mustn't remove the new payment's protection.
    $webhook($offSite, TransactionRecord::STATUS_PENDING);
    $webhook($offSite, $failed);
    check('Declined while another payment is being made: the value stays held', $hold($order)['status'] === 'held');
    $payment->status = $failed;
    $payment->message = 'Connection timed out.';
    $commerce->getTransactions()->saveTransaction($payment);
    check('Declined while another payment is being made: an unknown result for that one still needs review', $hold($order) === ['status' => 'review', 'transactionHash' => $payment->hash]);

    // Commerce stops the next payment before it creates a transaction, so the gateway is never contacted.
    $order = $newCart();
    $offSite = $sendOffSite($order);
    $claim($order);
    $webhook($offSite, $failed);
    check('Declined after another payment never reached the gateway: the hold is released', $hold($order)['status'] === 'released');

    // The customer comes back first, so their next payment has a new hold when the webhook repeats the decline.
    $order = $newCart();
    $offSite = $sendOffSite($order);
    $webhook($offSite, $failed);
    $claim($order);
    $webhook($offSite, $failed);
    check('Decline reported twice: the next payment keeps its hold', $hold($order) === ['status' => 'held', 'transactionHash' => null]);

    // Not a result for the payment itself.
    $order = $newCart();
    $webhook($sendOffSite($order), $failed, TransactionRecord::TYPE_REFUND);
    check('A failed refund: the hold needs review', $hold($order)['status'] === 'review');

    // The gateway changes its mind.
    $order = $newCart();
    $offSite = $sendOffSite($order);
    $webhook($offSite, $failed);
    $webhook($offSite, TransactionRecord::STATUS_SUCCESS);
    check('Declined, then paid: the order completes and the value is spent once', $load($order)->isCompleted && $hold($order)['status'] === 'spent' && (int)(new Query())->from('{{%giftvoucher_redemptions}}')->where(['orderId' => $order->id])->count() === 1);
} finally {
    $plugin->set('codeStorage', $originalStorage);
    $transaction->rollBack();
}

exit($failures ? 1 : 0);
