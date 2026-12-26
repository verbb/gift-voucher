<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// Checks that a payment which stops before it reaches the gateway gives its voucher value back, and that one which may have
// reached the gateway keeps it held.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
$purchasableId = (int)getenv('GIFT_VOUCHER_TEST_PURCHASABLE_ID');

if (!$craftPath || !$voucherId || !$purchasableId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT, GIFT_VOUCHER_TEST_VOUCHER_ID, and GIFT_VOUCHER_TEST_PURCHASABLE_ID for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\commerce\Plugin as Commerce;
use craft\commerce\base\Gateway;
use craft\commerce\base\RequestResponseInterface;
use craft\commerce\elements\Order;
use craft\commerce\gateways\Dummy;
use craft\commerce\models\Transaction;
use craft\commerce\models\payments\BasePaymentForm;
use craft\commerce\models\payments\DummyPaymentForm;
use craft\commerce\records\Transaction as TransactionRecord;
use craft\commerce\services\Gateways;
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

class UnsupportedPaymentTypeGateway extends Dummy
{
    public function supportsAuthorize(): bool
    {
        return false;
    }

    public function supportsPurchase(): bool
    {
        return false;
    }
}

class ErrorGateway extends Dummy
{
    public function authorize(Transaction $transaction, BasePaymentForm $form): RequestResponseInterface
    {
        throw new Error('The gateway stopped partway through.');
    }

    public function purchase(Transaction $transaction, BasePaymentForm $form): RequestResponseInterface
    {
        throw new Error('The gateway stopped partway through.');
    }
}

$plugin = GiftVoucher::$plugin;
$commerce = Commerce::getInstance();
$store = $commerce->getStores()->getPrimaryStore();
$referenceFormat = $store->getOrderReferenceFormat(false);
$gateways = $commerce->getGateways();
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

foreach ($gateways->getAllGateways() as $candidate) {
    if ($candidate instanceof Dummy) {
        $gateway = $candidate;

        break;
    }
}

if (!$gateway) {
    throw new RuntimeException('The development site must have a Dummy gateway.');
}

if ($store->getFreeOrderPaymentStrategy() !== 'complete') {
    throw new RuntimeException('The primary store must complete free orders without a gateway.');
}

$transaction = Craft::$app->getDb()->beginTransaction();
$finished = false;

try {
    $newCode = static function(float $amount) use ($voucherId): Code {
        $code = new Code(['voucherId' => $voucherId, 'codeKey' => 'UNSTARTED-' . bin2hex(random_bytes(8)), 'originalAmount' => $amount, 'currentAmount' => $amount, 'enabled' => true]);

        if (!Craft::$app->getElements()->saveElement($code)) {
            throw new RuntimeException(json_encode($code->getErrors()));
        }

        return $code;
    };
    // A 50 item, so a 20 code leaves 30 to pay and an 80 code covers the order.
    $newCart = static function(Code $code) use ($commerce, $gateway, $purchasableId, $storage, $store): Order {
        $storage->keys = [$code->codeKey];
        $order = new Order(['number' => bin2hex(random_bytes(16)), 'storeId' => $store->id, 'gatewayId' => $gateway->id, 'email' => 'unstarted-payment@example.test', 'suppressEmails' => true]);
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
    // Returns null when the payment went through, or what stopped it.
    $pay = static function(Order $order) use ($commerce): ?string {
        $order = Order::find()->id($order->id)->one();
        $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
        $form = new DummyPaymentForm();
        $form->setAttributes(['firstName' => 'Test', 'lastName' => 'Shopper', 'number' => '4242424242424242', 'expiry' => '12/2030', 'cvv' => '123'], false);
        $redirect = null;
        $payment = null;

        try {
            $commerce->getPayments()->processPayment($order, $form, $redirect, $payment);
        } catch (Throwable $e) {
            return $e->getMessage();
        }

        return null;
    };
    $holdStatus = static fn(Order $order): string|false => (new Query())->select('status')->from('{{%giftvoucher_reservations}}')->where(['orderNumber' => $order->number])->scalar();
    $useGateway = static function(string $class) use ($commerce, $gateway): void {
        $service = new class () extends Gateways {
            public ?Gateway $gateway = null;

            public function getGatewayById(int $id): ?Gateway
            {
                return $this->gateway;
            }
        };
        $service->gateway = new $class(['id' => $gateway->id, 'name' => $gateway->name, 'handle' => $gateway->handle, 'paymentType' => $gateway->paymentType, 'isFrontendEnabled' => true]);
        $commerce->set('gateways', $service);
    };
    $throw = static function(): void {
        throw new RuntimeException('Stopped by a module.');
    };
    $badReference = [
        static fn() => $store->setOrderReferenceFormat('{{ unstartedPaymentMissing() }}'),
        static fn() => $store->setOrderReferenceFormat($referenceFormat),
    ];

    // Each case has what stops the payment, what fixes it and whether the voucher covers the whole order.
    foreach ([
        'Payment type the gateway doesn’t support' => [static fn() => $useGateway(UnsupportedPaymentTypeGateway::class), static fn() => $commerce->set('gateways', $gateways), false],
        'Free order with a broken reference format' => [...$badReference, true],
        'Free order stopped by a listener' => [
            static fn() => Event::on(Order::class, Order::EVENT_BEFORE_COMPLETE_ORDER, $throw),
            static fn() => Event::off(Order::class, Order::EVENT_BEFORE_COMPLETE_ORDER, $throw),
            true,
        ],
        'Transaction stopped by a listener' => [
            static fn() => Event::on(Transactions::class, Transactions::EVENT_AFTER_CREATE_TRANSACTION, $throw),
            static fn() => Event::off(Transactions::class, Transactions::EVENT_AFTER_CREATE_TRANSACTION, $throw),
            false,
        ],
    ] as $name => [$break, $repair, $covered]) {
        $order = $newCart($newCode($covered ? 80 : 20));
        $break();

        try {
            $error = $pay($order);
        } finally {
            $repair();
        }

        // Commerce keeps this lock when a listener throws. It goes when the request ends, but this all runs in one.
        Craft::$app->getMutex()->release("orderComplete:$order->id");

        check("$name: the payment stops", $error !== null);
        check("$name: the customer can pay once it’s fixed", $pay($order) === null && $holdStatus($order) === 'spent');
    }

    // The hold already belongs to an off-site payment when the next one stops, so only that payment's result can release it.
    $order = $newCart($newCode(20));
    $plugin->getReservations()->reserveOrder($order, true);
    $payment = $commerce->getTransactions()->createTransaction($order, null, TransactionRecord::TYPE_PURCHASE);
    $payment->status = TransactionRecord::STATUS_REDIRECT;
    $commerce->getTransactions()->saveTransaction($payment);
    Event::on(Transactions::class, Transactions::EVENT_AFTER_CREATE_TRANSACTION, $throw);

    try {
        $error = $pay($order);
    } finally {
        Event::off(Transactions::class, Transactions::EVENT_AFTER_CREATE_TRANSACTION, $throw);
    }

    check('Stopped after an earlier payment: the earlier payment keeps the value held', $error !== null && $holdStatus($order) === 'held');
    $decline = $commerce->getTransactions()->createTransaction(null, $commerce->getTransactions()->getTransactionByHash($payment->hash));
    $decline->status = TransactionRecord::STATUS_FAILED;
    $commerce->getTransactions()->saveTransaction($decline);
    check('Stopped after an earlier payment: the value is released when that payment is declined', $holdStatus($order) === 'released');

    // The gateway may have taken the payment by the time this is thrown, and Commerce doesn't save a transaction for it.
    $order = $newCart($newCode(20));
    $useGateway(ErrorGateway::class);

    try {
        $error = $pay($order);
    } finally {
        $commerce->set('gateways', $gateways);
    }

    check('Error inside the gateway: the value stays held', $error !== null && $holdStatus($order) === 'held');
    check('Error inside the gateway: another payment is refused', $pay($order) !== null && $holdStatus($order) === 'held');

    // Nothing else pays for this order, so only the end of the request can release its value.
    $abandonedCode = $newCode(80);
    $abandonedOrder = $newCart($abandonedCode);
    $badReference[0]();

    try {
        $error = $pay($abandonedOrder);
    } finally {
        $badReference[1]();
    }

    check('Stopped payment: the value is held until the request ends', $error !== null && $holdStatus($abandonedOrder) === 'held');
    $finished = true;
} finally {
    $commerce->set('gateways', $gateways);
    $store->setOrderReferenceFormat($referenceFormat);

    // Runs after Gift Voucher's own shutdown function, which was added by the first payment above.
    register_shutdown_function(static function() use (&$abandonedCode, &$abandonedOrder, &$holdStatus, $finished, $plugin, $transaction): void {
        global $failures;

        try {
            if ($finished) {
                check('Stopped payment: the value is released when the request ends', $holdStatus($abandonedOrder) === 'released' && $plugin->getReservations()->getAvailableAmount($abandonedCode) === 80.0);
            }
        } finally {
            $transaction->rollBack();
        }

        exit($failures || !$finished ? 1 : 0);
    });
}
