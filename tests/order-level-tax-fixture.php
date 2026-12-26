<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
// Checks that a voucher covers tax charged on the whole order when `includeShipping` is off, as it does tax on line items,
// and that a completed order whose voucher already covered that tax keeps it when it's recalculated.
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
use verbb\giftvoucher\adjusters\GiftVoucherAdjuster;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\events\VoucherAdjustmentsEvent;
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

class OrderTaxShipping extends Component implements AdjusterInterface
{
    public static float $amount = 0;

    public function adjust(Order $order): array
    {
        if (!self::$amount) {
            return [];
        }

        $adjustment = new OrderAdjustment(['type' => 'shipping', 'name' => 'Fixture shipping', 'description' => '', 'amount' => self::$amount, 'included' => false, 'sourceSnapshot' => []]);
        $adjustment->setOrder($order);

        return [$adjustment];
    }
}

class OrderTaxTaxRate extends TaxRate
{
    public ?TaxAddressZone $fixtureZone = null;

    public function getTaxZone(): ?TaxAddressZone
    {
        return $this->fixtureZone;
    }
}

// Commerce's own tax adjuster with one rate held in memory. Orders have no address, so a removed rate's zone never matches.
class OrderTaxTax extends Tax
{
    public static ?OrderTaxTaxRate $rate = null;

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
        is_a($type, Tax::class, true) => OrderTaxTax::class,
        is_a($type, Shipping::class, true) => OrderTaxShipping::class,
        default => $type,
    }, $types));
});

// Keep the codes, orders and queued jobs inside one rollback. The settings and strategy only change in memory.
$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $taxCategoryId = Craft::$app->getElements()->getElementById($purchasableId)->getTaxCategory()->id;
    $newRate = static function(string $taxable, float $rate, bool $removed = false) use ($store, $taxCategoryId): OrderTaxTaxRate {
        $taxRate = new OrderTaxTaxRate(['name' => 'Fixture tax', 'rate' => $rate, 'include' => $removed, 'removeIncluded' => $removed, 'taxable' => $taxable, 'taxCategoryId' => $taxCategoryId, 'storeId' => $store->id]);
        $taxRate->fixtureZone = $removed ? new TaxAddressZone(['name' => 'Fixture zone', 'default' => false]) : null;

        return $taxRate;
    };
    $newCode = static function(float $amount) use ($voucherId): Code {
        $code = new Code(['voucherId' => $voucherId, 'codeKey' => 'ORDER-TAX-' . bin2hex(random_bytes(8)), 'originalAmount' => $amount, 'currentAmount' => $amount, 'enabled' => true]);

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
    $store->setMinimumTotalPriceStrategy('default');
    $settings->registerAdjuster = 'afterTax';

    // [taxable subject, shipping, includeShipping, code, expected vouchers, expected price], for a 50 item with 10% tax
    foreach ([
        'Tax on the item' => ['price', 10, false, 200, [-55.0], 10.0],
        'Tax on the order total' => ['order_total_price', 10, false, 200, [-56.0], 10.0],
        'Tax on the order total, no shipping' => ['order_total_price', 0, false, 200, [-55.0], 0.0],
        'Tax on the order shipping' => ['order_total_shipping', 10, false, 200, [-51.0], 10.0],
        'Tax on the order total, smaller code' => ['order_total_price', 10, false, 20, [-20.0], 46.0],
        'Tax on the order total, includeShipping on' => ['order_total_price', 10, true, 200, [-66.0], 0.0],
    ] as $name => [$taxable, $shipping, $includeShipping, $amount, $expectedVouchers, $expectedPrice]) {
        $settings->includeShipping = $includeShipping;
        OrderTaxShipping::$amount = $shipping;
        OrderTaxTax::$rate = $newRate($taxable, 0.1);
        $order = $newOrder([$newCode($amount)], 50);
        check("$name: the voucher covers what it should", $vouchers($order) === $expectedVouchers);
        check("$name: the customer pays the rest", round($order->getTotalPrice(), 2) === $expectedPrice);
    }

    $settings->includeShipping = false;
    OrderTaxShipping::$amount = 10;
    $includedRate = $newRate('order_total_price', 0.1);
    $includedRate->include = true;
    OrderTaxTax::$rate = $includedRate;
    $order = $newOrder([$newCode(200)], 50);
    check('Included tax on the order total: not added to the voucher', $vouchers($order) === [-50.0] && $order->getTotalPrice() === 10.0);

    // Give an order the voucher Craft 4 would have, which covered the tax, whatever the limit is now.
    OrderTaxTax::$rate = $newRate('order_total_price', 0.1);
    $resize = static function(VoucherAdjustmentsEvent $event): void {
        $event->adjustments[0]->amount = -56;
    };
    Event::on(GiftVoucherAdjuster::class, GiftVoucherAdjuster::EVENT_AFTER_VOUCHER_ADJUSTMENTS_CREATED, $resize);
    $code = $newCode(200);
    $order = $newOrder([$code], 50);
    Event::off(GiftVoucherAdjuster::class, GiftVoucherAdjuster::EVENT_AFTER_VOUCHER_ADJUSTMENTS_CREATED, $resize);
    $order->markAsComplete();
    check('Completed order: the code is debited', $balance($code) === 144.0);
    $order = Order::find()->id($order->id)->one();
    $order->setRecalculationMode(Order::RECALCULATION_MODE_ADJUSTMENTS_ONLY);
    $order->recalculate();

    if (!Craft::$app->getElements()->saveElement($order)) {
        throw new RuntimeException(json_encode($order->getErrors()));
    }

    $order = Order::find()->id($order->id)->one();
    check('Completed order: recalculating keeps the voucher', $vouchers($order) === [-56.0] && $order->getTotalPrice() === 10.0);
    check('Completed order: recalculating returns nothing to the code', $balance($code) === 144.0);
} finally {
    [$settings->registerAdjuster, $settings->includeShipping] = $originalSettings;
    $store->setMinimumTotalPriceStrategy($originalStrategy);
    $plugin->set('codeStorage', $originalStorage);
    $transaction->rollBack();
}
