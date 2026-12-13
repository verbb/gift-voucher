<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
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
use craft\commerce\models\TaxAddressZone;
use craft\commerce\models\TaxRate;
use craft\commerce\models\payments\DummyPaymentForm;
use craft\db\Query;
use Illuminate\Support\Collection;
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

// One in-memory 20% included tax rate with "Remove included tax" on, so the site's own tax setup doesn't matter.
// Orders have no address, so the zone matches only when it's the default zone.
class RemovedIncludedTaxFixtureTax extends Tax
{
    public static ?int $taxCategoryId = null;
    public static bool $zoneMatches = false;

    protected function getTaxRates(?int $storeId = null): Collection
    {
        $zone = new TaxAddressZone(['name' => 'Fixture zone', 'default' => self::$zoneMatches]);
        $rate = new class(['name' => 'Fixture GST', 'rate' => 0.2, 'include' => true, 'removeIncluded' => true, 'taxable' => 'price', 'taxCategoryId' => self::$taxCategoryId, 'storeId' => $storeId]) extends TaxRate {
            public ?TaxAddressZone $fixtureZone = null;

            public function getTaxZone(): ?TaxAddressZone
            {
                return $this->fixtureZone;
            }
        };
        $rate->fixtureZone = $zone;

        return collect([$rate]);
    }
}

$plugin = GiftVoucher::$plugin;
$commerce = Commerce::getInstance();
$settings = $plugin->getSettings();
$originalSettings = [$settings->registerAdjuster, $settings->includeShipping];
$originalStorage = $plugin->getCodeStorage();
$storage = new class extends Session {
    public array $keys = [];

    public function getCodeKeys(Order $order): array
    {
        return $this->keys;
    }
};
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

// The plugin defaults: vouchers apply before tax, and cover shipping.
$settings->registerAdjuster = 'beforeTax';
$settings->includeShipping = true;
$plugin->set('codeStorage', $storage);
Craft::$container->set(Tax::class, RemovedIncludedTaxFixtureTax::class);

// Keep fixtures, order completion, ledger writes, and queued jobs inside one rollback.
$transaction = Craft::$app->getDb()->beginTransaction();
try {
    $newCode = static function(float $amount) use ($voucherId): Code {
        $code = new Code([
            'voucherId' => $voucherId,
            'codeKey' => 'REMOVED-TAX-' . bin2hex(random_bytes(8)),
            'originalAmount' => $amount,
            'currentAmount' => $amount,
            'enabled' => true,
        ]);
        if (!Craft::$app->getElements()->saveElement($code)) {
            throw new RuntimeException(json_encode($code->getErrors()));
        }
        return $code;
    };
    $newOrder = static function(array $codes, bool $zoneMatches) use ($commerce, $gateway, $storage, $purchasableId): Order {
        $storage->keys = array_map(static fn(Code $code): string => $code->codeKey, $codes);
        RemovedIncludedTaxFixtureTax::$zoneMatches = $zoneMatches;
        $order = new Order([
            'number' => bin2hex(random_bytes(16)),
            'storeId' => $commerce->getStores()->getPrimaryStore()->id,
            'gatewayId' => $gateway->id,
            'email' => 'removed-included-tax@example.test',
            'suppressEmails' => true,
        ]);
        $item = $commerce->getLineItems()->create($order, ['purchasableId' => $purchasableId]);
        RemovedIncludedTaxFixtureTax::$taxCategoryId = $item->taxCategoryId;
        // A 120.00 price that includes 20.00 tax, run through the real order adjusters.
        $item->setPrice(120);
        $item->setPromotionalPrice(null);
        $order->setRecalculationMode(Order::RECALCULATION_MODE_ADJUSTMENTS_ONLY);
        $order->addLineItem($item);
        if (!Craft::$app->getElements()->saveElement($order)) {
            throw new RuntimeException(json_encode($order->getErrors()));
        }
        // Payment consumes persisted adjustments even when browser code storage has gone away.
        $order = Order::find()->id($order->id)->one();
        $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
        $storage->keys = [];
        return $order;
    };
    $pay = static function(Order $order) use ($commerce): void {
        $form = new DummyPaymentForm();
        $form->setAttributes(['firstName' => 'Test', 'lastName' => 'Shopper', 'number' => '4242424242424242', 'expiry' => '12/2030', 'cvv' => '123'], false);
        $redirect = null;
        $payment = null;
        $commerce->getPayments()->processPayment($order, $form, $redirect, $payment);
    };
    $amounts = static fn(Order $order, string $type): array => array_map(static fn($a): float => (float)$a->amount, array_values($order->getAdjustmentsByType($type)));
    $balance = static fn(Code $code): float => (float)(new Query())->select('currentAmount')->from('{{%giftvoucher_codes}}')->where(['id' => $code->id])->scalar();
    $spent = static fn(Order $order, Code $code): float => (float)Reservation::find()->where(['orderId' => $order->id, 'codeId' => $code->id, 'status' => 'spent'])->sum('amount');

    // [code amounts, zone matches, expected voucher adjustments, expected removed tax, expected total, expected balances]
    foreach ([
        'removed tax, one code' => [[200], false, [-100.0], [-20.0], 0.0, [100.0]],
        'removed tax, two codes' => [[70, 70], false, [-70.0, -30.0], [-20.0], 0.0, [0.0, 40.0]],
        'removed tax, partial code' => [[50], false, [-50.0], [-20.0], 50.0, [0.0]],
        'included tax kept' => [[200], true, [-120.0], [], 0.0, [80.0]],
    ] as $name => [$codeAmounts, $zoneMatches, $expectedVouchers, $expectedRemoved, $expectedTotal, $expectedBalances]) {
        $codes = array_map($newCode, $codeAmounts);
        $order = $newOrder($codes, $zoneMatches);
        check($name . ': included tax removed as expected', $amounts($order, 'discount') === $expectedRemoved);
        check($name . ': voucher adjustments cover only what is owed', $amounts($order, 'voucher') === $expectedVouchers);
        check($name . ': order total never goes below zero', $order->getTotal() === $expectedTotal && $order->getTotalPrice() === $expectedTotal);
        $pay($order);
        check($name . ': Commerce completes the order', $order->isCompleted);
        foreach ($codes as $index => $code) {
            check($name . ': code ' . $index . ' debited only what it covered', $balance($code) === $expectedBalances[$index] && $spent($order, $code) === $expectedVouchers[$index] * -1);
        }
    }
} finally {
    Craft::$container->clear(Tax::class);
    $plugin->set('codeStorage', $originalStorage);
    [$settings->registerAdjuster, $settings->includeShipping] = $originalSettings;
    $transaction->rollBack();
}
