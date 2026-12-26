<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// Checks that a payment refused by another plugin or module before it reaches the gateway doesn't hold any voucher value,
// and that a payment which does go ahead still holds it first.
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
use craft\commerce\events\ProcessPaymentEvent;
use craft\commerce\gateways\Dummy;
use craft\commerce\models\payments\DummyPaymentForm;
use craft\commerce\services\Payments;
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
        $code = new Code(['voucherId' => $voucherId, 'codeKey' => 'REFUSED-' . bin2hex(random_bytes(8)), 'originalAmount' => 20, 'currentAmount' => 20, 'enabled' => true]);

        if (!Craft::$app->getElements()->saveElement($code)) {
            throw new RuntimeException(json_encode($code->getErrors()));
        }

        $storage->keys = [$code->codeKey];
        $order = new Order(['number' => bin2hex(random_bytes(16)), 'storeId' => $commerce->getStores()->getPrimaryStore()->id, 'gatewayId' => $gateway->id, 'email' => 'refused-payment@example.test', 'suppressEmails' => true]);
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
        } catch (PaymentException | RuntimeException $e) {
            return $e->getMessage();
        }

        return null;
    };
    $hold = static fn(Order $order): array => (new Query())->select(['status', 'transactionHash'])->from('{{%giftvoucher_reservations}}')->where(['orderNumber' => $order->number])->one() ?: [];
    $good = '4242424242424242';

    foreach ([
        'Refused' => static function(ProcessPaymentEvent $event): void {
            $event->isValid = false;
        },
        'Refused and handled' => static function(ProcessPaymentEvent $event): void {
            $event->isValid = false;
            $event->handled = true;
        },
        'Refused with an exception' => static function(): void {
            throw new RuntimeException('Refused by a module.');
        },
    ] as $name => $rule) {
        // Added after Gift Voucher's own listeners, and then before them, as a module's can be.
        foreach ([true, false] as $append) {
            $position = $append ? 'last' : 'first';
            $order = $newCart();
            Event::on(Payments::class, Payments::EVENT_BEFORE_PROCESS_PAYMENT, $rule, null, $append);
            $refused = $pay($order, $good);
            Event::off(Payments::class, Payments::EVENT_BEFORE_PROCESS_PAYMENT, $rule);
            check("$name, listener added $position: no value is held", $refused !== null && $hold($order) === []);
            check("$name, listener added $position: the customer can pay once it passes", $pay($order, $good) === null && $hold($order)['status'] === 'spent');
        }
    }

    // A known limit. Yii stops at the first listener that sets `handled`, so Gift Voucher never sees this payment. No value
    // is held while the gateway is contacted, and it's only checked when the order completes.
    $duringPayment = null;
    $order = $newCart();
    Event::on(Payments::class, Payments::EVENT_BEFORE_PROCESS_PAYMENT, $allow = static function(ProcessPaymentEvent $event): void {
        $event->handled = true;
    });
    Event::on(Transactions::class, Transactions::EVENT_AFTER_CREATE_TRANSACTION, $readHold = static function() use (&$duringPayment, $hold, $order): void {
        $duringPayment = $hold($order);
    });
    $error = $pay($order, $good);
    Event::off(Transactions::class, Transactions::EVENT_AFTER_CREATE_TRANSACTION, $readHold);
    Event::off(Payments::class, Payments::EVENT_BEFORE_PROCESS_PAYMENT, $allow);
    echo 'Note, a known limit: value held while a payment that was allowed and handled is with the gateway: ' . ($duringPayment ? 'yes' : 'no') . "\n";
    check('Allowed and handled: the order completes and the value is spent', $error === null && $hold($order)['status'] === 'spent');

    // A second request for the same order has to find the first one's hold before either payment is saved.
    $order = $newCart();
    $duringPayment = null;
    Event::on(Transactions::class, Transactions::EVENT_AFTER_CREATE_TRANSACTION, $readHold = static function() use (&$duringPayment, $hold, $order): void {
        $duringPayment = $hold($order);
    });
    $pay($order, $good);
    Event::off(Transactions::class, Transactions::EVENT_AFTER_CREATE_TRANSACTION, $readHold);
    check('Accepted: the value is held before the gateway is contacted', $duringPayment === ['status' => 'held', 'transactionHash' => null]);
} finally {
    $plugin->set('codeStorage', $originalStorage);
    $transaction->rollBack();
}

exit($failures ? 1 : 0);
