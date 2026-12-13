<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
// Recreates orders redeemed by 4.0.19 and earlier (a redemption with no checkout hold), then checks that the upgrade
// migration lets a later payment on those orders through without holding or debiting the code again.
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

$migrationClass = 'verbb\giftvoucher\migrations\m261209_200000_legacy_redemption_reservations';
$plugin = GiftVoucher::$plugin;
$reservations = $plugin->getReservations();
$commerce = Commerce::getInstance();
$originalStorage = $plugin->getCodeStorage();
$storage = new class extends Session {
    public array $keys = [];

    public function getCodeKeys(Order $order): array
    {
        return $this->keys;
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
            'codeKey' => 'LEGACY-REDEMPTION-' . bin2hex(random_bytes(8)),
            'originalAmount' => $amount,
            'currentAmount' => $amount,
            'enabled' => true,
        ]);
        if (!Craft::$app->getElements()->saveElement($code)) {
            throw new RuntimeException(json_encode($code->getErrors()));
        }
        return $code;
    };
    // Complete a real order with the code, then remove its hold, which leaves the ledger as 4.0.19 wrote it.
    $legacyOrder = static function(Code $code, float $price) use ($commerce, $gateway, $storage, $purchasableId): Order {
        $storage->keys = [$code->codeKey];
        $order = new Order([
            'number' => bin2hex(random_bytes(16)),
            'storeId' => $commerce->getStores()->getPrimaryStore()->id,
            'gatewayId' => $gateway->id,
            'email' => 'legacy-redemption@example.test',
            'suppressEmails' => true,
        ]);
        $item = $commerce->getLineItems()->create($order, ['purchasableId' => $purchasableId]);
        $item->setPrice($price);
        $item->setPromotionalPrice(null);
        $order->setRecalculationMode(Order::RECALCULATION_MODE_ADJUSTMENTS_ONLY);
        $order->addLineItem($item);
        if (!Craft::$app->getElements()->saveElement($order)) {
            throw new RuntimeException(json_encode($order->getErrors()));
        }
        $order = Order::find()->id($order->id)->one();
        $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
        $storage->keys = [];
        $form = new DummyPaymentForm();
        $form->setAttributes(['firstName' => 'Test', 'lastName' => 'Shopper', 'number' => '4242424242424242', 'expiry' => '12/2030', 'cvv' => '123'], false);
        $redirect = null;
        $payment = null;
        $commerce->getPayments()->processPayment($order, $form, $redirect, $payment);
        if (!$order->isCompleted) {
            throw new RuntimeException('The fixture order did not complete.');
        }
        Craft::$app->getDb()->createCommand()->delete('{{%giftvoucher_reservations}}', ['orderNumber' => $order->number])->execute();
        Craft::$app->getDb()->createCommand()->update('{{%giftvoucher_redemptions}}', ['reservationId' => null], ['orderId' => $order->id])->execute();
        return Order::find()->id($order->id)->one();
    };
    $balance = static fn(Code $code): float => (float)(new Query())->select('currentAmount')->from('{{%giftvoucher_codes}}')->where(['id' => $code->id])->scalar();
    $available = static fn(Code $code): float => $reservations->getAvailableAmount(Code::find()->id($code->id)->status(null)->one());
    $redemptions = static fn(Order $order): array => (new Query())->select(['id', 'reservationId'])->from('{{%giftvoucher_redemptions}}')->where(['orderId' => $order->id])->all();
    $holds = static fn(Order $order, string $status): int => (int)Reservation::find()->where(['orderNumber' => $order->number, 'status' => $status])->count();
    $payBalance = static function(Order $order) use ($reservations): ?string {
        // The same claim Commerce's before-payment event makes for any later payment on the order.
        try {
            $reservations->reserveOrder($order, true);
            return null;
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
    };

    // A $40 code fully spent by a $100 order, and a $250 code that kept $150 after another.
    $spentCode = $newCode(40);
    $spentOrder = $legacyOrder($spentCode, 100);
    $partCode = $newCode(250);
    $partOrder = $legacyOrder($partCode, 100);
    // A $250 code whose order was paid after upgrading without the migration, which left a second hold behind.
    $heldCode = $newCode(250);
    $heldOrder = $legacyOrder($heldCode, 100);
    $reservations->reserveOrder($heldOrder, true);
    check('Legacy state: ledger has redemptions without holds', $balance($spentCode) === 0.0 && $balance($partCode) === 150.0 && $holds($spentOrder, 'spent') === 0 && $holds($heldOrder, 'held') === 1);

    if (class_exists($migrationClass)) {
        (new $migrationClass())->safeUp();
        // Running it again must not change anything.
        (new $migrationClass())->safeUp();
    } else {
        echo "Upgrade migration not present\n";
    }

    foreach (['Spent code' => [$spentCode, $spentOrder, 0.0], 'Code with value left' => [$partCode, $partOrder, 150.0], 'Code with a duplicate hold' => [$heldCode, $heldOrder, 150.0]] as $name => [$code, $order, $remaining]) {
        $error = $payBalance($order);
        check($name . ': a later payment is accepted', $error === null);
        check($name . ': no new hold is left on the code', $holds($order, 'held') === 0 && $available($code) === $remaining);
        $ledger = $redemptions($order);
        check($name . ': the redemption is linked to one spent hold', $holds($order, 'spent') === 1 && count($ledger) === 1 && (int)$ledger[0]['reservationId'] === (int)Reservation::findOne(['orderNumber' => $order->number])->id);
        $reservations->redeemOrder($order);
        check($name . ': redeeming again does not debit the code twice', $balance($code) === $remaining && count($redemptions($order)) === 1);
    }
} finally {
    $plugin->set('codeStorage', $originalStorage);
    $transaction->rollBack();
}
