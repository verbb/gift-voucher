<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
// Checks that a voucher is only charged what it takes off the order's price under each of Commerce's minimum total price
// strategies. With the Shipping strategy, the customer always pays at least the shipping cost.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
$purchasableId = (int)getenv('GIFT_VOUCHER_TEST_PURCHASABLE_ID');

if (!$craftPath || !$voucherId || !$purchasableId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT, GIFT_VOUCHER_TEST_VOUCHER_ID, and GIFT_VOUCHER_TEST_PURCHASABLE_ID for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\commerce\Plugin as Commerce;
use craft\commerce\adjusters\Discount;
use craft\commerce\adjusters\Shipping;
use craft\commerce\adjusters\Tax;
use craft\commerce\base\AdjusterInterface;
use craft\commerce\elements\Order;
use craft\commerce\models\OrderAdjustment;
use craft\commerce\models\TaxAddressZone;
use craft\commerce\models\TaxRate;
use craft\commerce\services\OrderAdjustments;
use craft\db\Query;
use Illuminate\Support\Collection;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\storage\Session;
use yii\base\Component;
use yii\base\Event;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }

    echo $name . ": PASS\n";
}

class MinimumPriceShipping extends Component implements AdjusterInterface
{
    public static array $amounts = [];

    public function adjust(Order $order): array
    {
        return array_map(static function(float $amount) use ($order): OrderAdjustment {
            $adjustment = new OrderAdjustment(['type' => 'shipping', 'name' => 'Fixture shipping', 'description' => '', 'amount' => $amount, 'included' => false, 'sourceSnapshot' => []]);
            $adjustment->setOrder($order);

            return $adjustment;
        }, self::$amounts);
    }
}

class MinimumPriceTaxRate extends TaxRate
{
    public ?TaxAddressZone $fixtureZone = null;

    public function getTaxZone(): ?TaxAddressZone
    {
        return $this->fixtureZone;
    }
}

// Commerce's own tax adjuster with one rate held in memory. Orders have no address, so a removed rate's zone never matches.
class MinimumPriceTax extends Tax
{
    public static ?MinimumPriceTaxRate $rate = null;

    protected function getTaxRates(?int $storeId = null): Collection
    {
        return new Collection(array_filter([self::$rate]));
    }
}

$plugin = GiftVoucher::$plugin;
$commerce = Commerce::getInstance();
$store = $commerce->getStores()->getPrimaryStore();
$settings = $plugin->getSettings();
$originalSettings = [$settings->registerAdjuster, $settings->includeShipping];
$originalStrategy = $store->getMinimumTotalPriceStrategy(false);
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

// Swap the site's own shipping, tax and discounts out in place, so the voucher adjusters keep their positions.
Event::on(OrderAdjustments::class, OrderAdjustments::EVENT_REGISTER_ORDER_ADJUSTERS, static function($event): void {
    $types = array_filter($event->types, static fn(string $type): bool => !is_a($type, Discount::class, true));
    $event->types = array_values(array_map(static fn(string $type): string => match (true) {
        is_a($type, Tax::class, true) => MinimumPriceTax::class,
        is_a($type, Shipping::class, true) => MinimumPriceShipping::class,
        default => $type,
    }, $types));
});

// Keep the codes, orders and queued jobs inside one rollback. The settings and strategy only change in memory.
$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $taxCategoryId = Craft::$app->getElements()->getElementById($purchasableId)->getTaxCategory()->id;
    $newRate = static function(string $taxable, float $rate, bool $removed = false) use ($store, $taxCategoryId): MinimumPriceTaxRate {
        $taxRate = new MinimumPriceTaxRate(['name' => 'Fixture tax', 'rate' => $rate, 'include' => $removed, 'removeIncluded' => $removed, 'taxable' => $taxable, 'taxCategoryId' => $taxCategoryId, 'storeId' => $store->id]);
        $taxRate->fixtureZone = $removed ? new TaxAddressZone(['name' => 'Fixture zone', 'default' => false]) : null;

        return $taxRate;
    };
    $newCode = static function(float $amount) use ($voucherId): Code {
        $code = new Code(['voucherId' => $voucherId, 'codeKey' => 'MINIMUM-PRICE-' . bin2hex(random_bytes(8)), 'originalAmount' => $amount, 'currentAmount' => $amount, 'enabled' => true]);

        if (!Craft::$app->getElements()->saveElement($code)) {
            throw new RuntimeException(json_encode($code->getErrors()));
        }

        return $code;
    };
    $newOrder = static function(array $codes, float $price) use ($commerce, $store, $storage, $purchasableId): Order {
        $storage->keys = array_map(static fn(Code $code): string => $code->codeKey, $codes);
        $order = new Order(['number' => bin2hex(random_bytes(16)), 'storeId' => $store->id, 'email' => 'voucher-limit@example.test', 'suppressEmails' => true]);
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
    $vouchers = static fn(Order $order): array => array_map(static fn($a): float => round((float)$a->amount, 2), array_values($order->getAdjustmentsByType('voucher')));
    $balance = static fn(Code $code): float => (float)(new Query())->select('currentAmount')->from('{{%giftvoucher_codes}}')->where(['id' => $code->id])->scalar();
    MinimumPriceShipping::$amounts = [10];

    // [strategy, tax rate, codes, includeShipping, price, expected vouchers for beforeTax and afterTax, expected price for each]
    foreach ([
        'Default strategy' => ['default', null, [100], true, 50, [-60.0], [-60.0], 0.0, 0.0],
        'Zero strategy' => ['zero', null, [100], true, 50, [-60.0], [-60.0], 0.0, 0.0],
        'Shipping strategy, code covers the order' => ['shipping', null, [100], true, 50, [-50.0], [-50.0], 10.0, 10.0],
        'Shipping strategy, code covers part of the shipping' => ['shipping', null, [55], true, 50, [-50.0], [-50.0], 10.0, 10.0],
        'Shipping strategy, code leaves more than the shipping' => ['shipping', null, [40], true, 50, [-40.0], [-40.0], 20.0, 20.0],
        'Shipping strategy, two codes' => ['shipping', null, [30, 70], true, 50, [-30.0, -20.0], [-30.0, -20.0], 10.0, 10.0],
        'Shipping strategy, includeShipping off' => ['shipping', null, [100], false, 50, [-50.0], [-50.0], 10.0, 10.0],
        'Shipping strategy, nothing to cover but shipping' => ['shipping', null, [100], true, 0, [0.0], [0.0], 10.0, 10.0],
        'Shipping strategy, tax added' => ['shipping', ['price', 0.1], [100], true, 50, [-50.0], [-55.0], 15.0, 10.0],
        'Shipping strategy, included tax removed' => ['shipping', ['price', 0.2, true], [200], true, 120, [-100.0], [-100.0], 10.0, 10.0],
        'Shipping strategy, included tax removed, two codes' => ['shipping', ['price', 0.2, true], [70, 70], true, 120, [-70.0, -30.0], [-70.0, -30.0], 10.0, 10.0],
        'Shipping strategy, included tax removed, includeShipping off' => ['shipping', ['price', 0.2, true], [200], false, 120, [-100.0], [-100.0], 10.0, 10.0],
    ] as $name => [$strategy, $rate, $codeAmounts, $includeShipping, $price, $beforeTax, $afterTax, $beforeTaxPrice, $afterTaxPrice]) {
        $store->setMinimumTotalPriceStrategy($strategy);
        $settings->includeShipping = $includeShipping;
        MinimumPriceTax::$rate = $rate ? $newRate(...$rate) : null;

        foreach (['beforeTax' => [$beforeTax, $beforeTaxPrice], 'afterTax' => [$afterTax, $afterTaxPrice]] as $position => [$expectedVouchers, $expectedPrice]) {
            $settings->registerAdjuster = $position;
            $withoutVoucher = $newOrder([], $price)->getTotalPrice();
            $order = $newOrder(array_map($newCode, $codeAmounts), $price);
            check("$name ($position): the voucher covers what it can", $vouchers($order) === $expectedVouchers);
            check("$name ($position): the customer pays the rest", round($order->getTotalPrice(), 2) === $expectedPrice);
            // Tax worked out after the voucher can take the price down by more than the voucher, but never by less.
            check("$name ($position): the voucher isn't charged more than the price drops", round($withoutVoucher - $order->getTotalPrice() + array_sum($vouchers($order)), 2) >= 0);
        }
    }

    // Added up as floats, as Commerce 5.1 does, these come to slightly more than their total.
    $store->setMinimumTotalPriceStrategy('shipping');
    $settings->includeShipping = true;
    MinimumPriceTax::$rate = null;

    foreach (['11.85' => [3.95, 3.95, 3.95], '0.3' => [0.1, 0.2]] as $shipping => $amounts) {
        MinimumPriceShipping::$amounts = $amounts;

        foreach (['beforeTax', 'afterTax'] as $position) {
            $settings->registerAdjuster = $position;
            $order = $newOrder([$newCode(500)], 50);
            check("Shipping of $shipping over several adjustments ($position): the customer pays the shipping", $vouchers($order) === [-50.0] && round($order->getTotalPrice(), 2) === (float)$shipping);
        }
    }

    MinimumPriceShipping::$amounts = [10];

    // The code is debited what the voucher shows.
    $store->setMinimumTotalPriceStrategy('shipping');
    $settings->registerAdjuster = 'beforeTax';
    $settings->includeShipping = true;
    MinimumPriceTax::$rate = null;
    $code = $newCode(100);
    $newOrder([$code], 50)->markAsComplete();
    check('Completed order: the code keeps the shipping cost', $balance($code) === 50.0);
} finally {
    [$settings->registerAdjuster, $settings->includeShipping] = $originalSettings;
    $store->setMinimumTotalPriceStrategy($originalStrategy);
    $plugin->set('codeStorage', $originalStorage);
    $transaction->rollBack();
}
