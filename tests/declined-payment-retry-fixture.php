<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// Checks that a customer can keep trying to pay after a declined payment, while an off-site attempt is still open or
// after one was declined, and that a payment with an unknown result keeps its value held without blocking the order.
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
use craft\commerce\events\TransactionEvent;
use craft\commerce\gateways\Dummy;
use craft\commerce\models\Transaction;
use craft\commerce\models\payments\DummyPaymentForm;
use craft\commerce\records\Transaction as TransactionRecord;
use craft\commerce\services\Transactions;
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

$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $newCart = static function() use ($commerce, $gateway, $storage, $voucherId, $purchasableId): Order {
        $code = new Code(['voucherId' => $voucherId, 'codeKey' => 'DECLINED-' . bin2hex(random_bytes(8)), 'originalAmount' => 20, 'currentAmount' => 20, 'enabled' => true]);

        if (!Craft::$app->getElements()->saveElement($code)) {
            throw new RuntimeException(json_encode($code->getErrors()));
        }

        $storage->keys = [$code->codeKey];
        $order = new Order(['number' => bin2hex(random_bytes(16)), 'storeId' => $commerce->getStores()->getPrimaryStore()->id, 'gatewayId' => $gateway->id, 'email' => 'declined-payment@example.test', 'suppressEmails' => true]);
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
    // What Commerce saves when a gateway answers with a redirect, and the customer is sent to it.
    $sendOffSite = static function(Order $order) use ($commerce, $plugin): Transaction {
        try {
            $plugin->getReservations()->reserveOrder($order, true);
        } catch (RuntimeException $e) {
            check('An off-site attempt can start (' . $e->getMessage() . ')', false);
        }

        $payment = $commerce->getTransactions()->createTransaction($order, null, TransactionRecord::TYPE_PURCHASE);
        $payment->status = TransactionRecord::STATUS_REDIRECT;
        $commerce->getTransactions()->saveTransaction($payment);

        return $payment;
    };
    // What Commerce does when the customer comes back from a gateway that declined them.
    $declineOffSite = static function(Transaction $payment) use ($commerce): void {
        $child = $commerce->getTransactions()->createTransaction(null, $payment);
        $child->status = TransactionRecord::STATUS_FAILED;
        $child->message = 'Declined by the gateway.';
        $commerce->getTransactions()->saveTransaction($child);
        $commerce->getPayments()->trigger($commerce->getPayments()::EVENT_AFTER_COMPLETE_PAYMENT, new TransactionEvent(['transaction' => $payment]));
    };
    // What's left of the order's code for any other order.
    $available = static fn(Order $order): float => (float)(new Query())
        ->select(['codes.currentAmount'])
        ->from(['codes' => '{{%giftvoucher_codes}}'])
        ->innerJoin(['reservations' => '{{%giftvoucher_reservations}}'], '[[reservations.codeId]] = [[codes.id]]')
        ->where(['reservations.orderNumber' => $order->number])
        ->scalar() - (float)(new Query())->from('{{%giftvoucher_reservations}}')->where(['orderNumber' => $order->number, 'status' => ['held', 'review']])->sum('amount');
    $hold = static fn(Order $order): array => (new Query())->select(['status', 'transactionHash'])->from('{{%giftvoucher_reservations}}')->where(['orderNumber' => $order->number])->one() ?: [];
    $good = '4242424242424242';
    $bad = '4111111111111111';

    $order = $newCart();
    $declined = $pay($order, $bad);
    check('Decline alone: the hold is released', $declined !== null && $hold($order)['status'] === 'released');
    check('Decline alone: another card is accepted', $pay($order, $good) === null && $hold($order)['status'] === 'spent');

    $order = $newCart();
    $offSite = $sendOffSite($order);
    $pay($order, $bad);
    check('Open off-site attempt, then a decline: the value stays held for the open attempt', $hold($order) === ['status' => 'held', 'transactionHash' => $offSite->hash]);
    $pay($order, $bad);
    check('Open off-site attempt, then another decline: the value stays held', $hold($order)['status'] === 'held');
    check('Open off-site attempt, then a decline: another card is accepted', $pay($order, $good) === null && $hold($order)['status'] === 'spent');

    $order = $newCart();
    $offSite = $sendOffSite($order);
    $declineOffSite($sendOffSite($order));
    check('Two off-site attempts, one declined: the value stays held for the other', $hold($order) === ['status' => 'held', 'transactionHash' => $offSite->hash]);
    check('Two off-site attempts, one declined: a card is accepted', $pay($order, $good) === null && $hold($order)['status'] === 'spent');

    $order = $newCart();
    $declineOffSite($sendOffSite($order));
    check('Declined off-site attempt: the hold is released', $hold($order)['status'] === 'released');
    $pay($order, $bad);
    check('Declined off-site attempt, then a decline: the hold is released', $hold($order)['status'] === 'released');
    $declineOffSite($sendOffSite($order));
    check('Declined off-site attempt twice: the hold is released', $hold($order)['status'] === 'released');
    check('Declined off-site attempt twice: a card is accepted', $pay($order, $good) === null && $hold($order)['status'] === 'spent');

    // A gateway's webhook can save the decline before the customer comes back.
    $order = $newCart();
    $offSite = $sendOffSite($order);
    $child = $commerce->getTransactions()->createTransaction(null, $offSite);
    $child->status = TransactionRecord::STATUS_FAILED;
    $commerce->getTransactions()->saveTransaction($child);
    $declineOffSite($offSite);
    check('Off-site attempt declined by webhook, then by the customer returning: the hold is released', $hold($order)['status'] === 'released');

    // A failed transaction without a gateway's answer, as Commerce saves when the request to the gateway breaks. Its
    // result is unknown, so a decline of any other payment can't settle it.
    $break = static function(Order $order) use ($commerce): Transaction {
        $payment = $commerce->getTransactions()->createTransaction($order, null, TransactionRecord::TYPE_PURCHASE);
        $payment->status = TransactionRecord::STATUS_FAILED;
        $payment->message = 'Connection timed out.';
        $commerce->getTransactions()->saveTransaction($payment);

        return $payment;
    };

    $order = $newCart();
    $offSite = $sendOffSite($order);
    $broken = $break($order);
    $needsReview = ['status' => 'review', 'transactionHash' => $broken->hash];
    check('Unknown result: the hold needs review', $hold($order) === $needsReview);
    check('Unknown result: another card can be tried, and its decline leaves the hold in review', $pay($order, $bad) === Craft::t('commerce', 'Dummy gateway payment failed.') && $hold($order) === $needsReview);
    check('Unknown result: other orders can’t use the value', $available($order) === 0.0);
    $declineOffSite($offSite);
    check('Unknown result, then the only off-site attempt is declined: the hold still needs review', $hold($order) === $needsReview);
    check('Unknown result, then a good card: the order completes and the value is spent once', $pay($order, $good) === null && $hold($order)['status'] === 'spent' && $available($order) === 0.0);

    // The first payment went through after all, and the gateway's webhook reports it once another card has paid.
    $child = $commerce->getTransactions()->createTransaction(null, $commerce->getTransactions()->getTransactionByHash($broken->hash));
    $child->status = TransactionRecord::STATUS_SUCCESS;
    $commerce->getTransactions()->saveTransaction($child);
    check('Unknown result that succeeds after another card paid: the value is still only spent once', $hold($order)['status'] === 'spent' && $available($order) === 0.0 && (int)(new Query())->from('{{%giftvoucher_redemptions}}')->where(['orderId' => $order->id])->count() === 1);

    // The same, but the first payment is reported while the second is still open off-site.
    $order = $newCart();
    $broken = $break($order);
    $sendOffSite($order);
    $child = $commerce->getTransactions()->createTransaction(null, $commerce->getTransactions()->getTransactionByHash($broken->hash));
    $child->status = TransactionRecord::STATUS_SUCCESS;
    $commerce->getTransactions()->saveTransaction($child);
    check('Unknown result that succeeds while another payment is open: the order completes and the value is spent', Order::find()->id($order->id)->status(null)->one()->isCompleted && $hold($order)['status'] === 'spent' && $available($order) === 0.0);

    $order = $newCart();
    $first = $sendOffSite($order);
    $second = $sendOffSite($order);
    $broken = $break($order);
    $needsReview = ['status' => 'review', 'transactionHash' => $broken->hash];
    $declineOffSite($first);
    check('Unknown result, then one of two off-site attempts is declined: the hold still needs review', $hold($order) === $needsReview);
    $declineOffSite($second);
    check('Unknown result, then both off-site attempts are declined: the hold still needs review', $hold($order) === $needsReview);

    // Two card payments at once, where the first breaks while the second is with the gateway.
    $order = $newCart();
    $sendOffSite($order);
    $broken = null;
    // Commerce creates the transaction after the value is held, and right before it contacts the gateway.
    Event::on(Transactions::class, Transactions::EVENT_AFTER_CREATE_TRANSACTION, $breakDuringPayment = static function(TransactionEvent $event) use (&$broken, &$breakDuringPayment, $break): void {
        Event::off(Transactions::class, Transactions::EVENT_AFTER_CREATE_TRANSACTION, $breakDuringPayment);
        $broken = $break($event->transaction->getOrder());
    });
    $pay($order, $bad);
    check('Unknown result during a payment that is declined: the hold still needs review', $hold($order) === ['status' => 'review', 'transactionHash' => $broken->hash]);
    check('Unknown result during a payment that is declined: another card is accepted', $pay($order, $good) === null && $hold($order)['status'] === 'spent');
} finally {
    $plugin->set('codeStorage', $originalStorage);
    $transaction->rollBack();
}

exit($failures ? 1 : 0);
