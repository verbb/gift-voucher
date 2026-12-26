<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
// Checks that a voucher code can be added to an order that's already covered to the cent, where adding up the vouchers as
// floats leaves a tiny remainder. Settings are changed in memory, and everything else is rolled back.
// Needs Commerce 5.3.13 or later to show the main bug. The removed tax cases show theirs from 5.2.9. Some older releases
// can throw on their own total with these amounts, so those cases are skipped there. Run it on the lowest supported version
// as well, as the cases that are left work today.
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
use craft\commerce\models\Store;
use craft\commerce\services\OrderAdjustments;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\adjusters\GiftVoucherAdjuster;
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

// Adds the same shipping cost to each line item, as a per item rate does, and can make every item free.
class CoveredOrderCosts extends Component implements AdjusterInterface
{
    public static float $shipping = 0;
    public static bool $free = false;

    public function adjust(Order $order): array
    {
        $adjustments = [];

        foreach ($order->getLineItems() as $lineItem) {
            foreach (array_filter(['shipping' => self::$shipping, 'discount' => self::$free ? $lineItem->getSubtotal() * -1 : 0]) as $type => $amount) {
                $adjustment = new OrderAdjustment(['type' => $type, 'name' => 'Fixture ' . $type, 'description' => '', 'amount' => $amount, 'included' => false, 'sourceSnapshot' => []]);
                $adjustment->setOrder($order);
                $adjustment->setLineItem($lineItem);
                $adjustments[] = $adjustment;
            }
        }

        return $adjustments;
    }
}

// Takes tax off the first line item, as Commerce does for a customer who doesn't pay the tax included in its price.
class CoveredOrderRemovedTax extends Component implements AdjusterInterface
{
    public static float $amount = 0;

    public function adjust(Order $order): array
    {
        if (!self::$amount) {
            return [];
        }

        $adjustment = new OrderAdjustment(['type' => 'discount', 'name' => 'Fixture removed tax', 'description' => '', 'amount' => self::$amount * -1, 'included' => false, 'sourceSnapshot' => []]);
        $adjustment->setOrder($order);
        $adjustment->setLineItem($order->getLineItems()[0]);

        return [$adjustment];
    }
}

// Use the fixture's shipping and tax, and leave out the site's own discounts so they can't change the totals.
Event::on(OrderAdjustments::class, OrderAdjustments::EVENT_REGISTER_ORDER_ADJUSTERS, static function($event): void {
    $types = array_filter($event->types, static fn(string $type): bool => !is_a($type, Discount::class, true));
    $event->types = array_values(array_map(static fn(string $type): string => match (true) {
        is_a($type, Shipping::class, true) => CoveredOrderCosts::class,
        is_a($type, Tax::class, true) => CoveredOrderRemovedTax::class,
        default => $type,
    }, $types));
});

// Console requests have no session, so keep the applied codes in memory.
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
GiftVoucher::$plugin->set('codeStorage', $storage);

$commerce = Commerce::getInstance();
$elements = Craft::$app->getElements();
$settings = GiftVoucher::$plugin->getSettings();
$store = $commerce->getStores()->getPrimaryStore();
$originalIncludeShipping = $settings->includeShipping;
$originalRegisterAdjuster = $settings->registerAdjuster;
$originalStrategy = $store->getMinimumTotalPriceStrategy(false);
$originalCurrency = $store->getCurrency();
$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $settings->registerAdjuster = 'beforeTax';
    $store->setMinimumTotalPriceStrategy(Store::MINIMUM_TOTAL_PRICE_STRATEGY_DEFAULT);

    // Each case has the lowest Commerce version it can run on, the currency, the item prices, line shipping, whether the items
    // are free, the tax removed after the vouchers, the codes, what each code should cover and what's left to pay.
    foreach ([
        ['An order covered to the cent takes a third code', '5.1.0', 'USD', true, [12.96], 0, false, 0, [8.20, 4.76, 10], [8.20, 4.76, 0], 0],
        ['Shipping covered to the cent takes a third code', '5.1.0', 'USD', true, [0], 12.96, false, 0, [8.20, 4.76, 10], [8.20, 4.76, 0], 0],
        ['An order covered to the cent takes a fourth code', '5.3.13', 'USD', true, [30.95], 0, false, 0, [9.99, 20, 0.96, 50], [9.99, 20, 0.96, 0], 0],
        ['A code covers what the others left', '5.3.13', 'USD', true, [30.95], 0, false, 0, [9.99, 20, 50], [9.99, 20, 0.96], 0],
        ['A code covers what one other left', '5.1.0', 'USD', true, [163.52], 0, false, 0, [62.83, 105.69], [62.83, 100.69], 0],
        ['A covered item takes a second code when shipping is left out', '5.1.0', 'USD', false, [25], 7.95, false, 0, [25, 10], [25, 0], 7.95],
        ['Free items take a code when shipping is left out', '5.1.0', 'USD', false, [20, 20, 20], 3.95, true, 0, [10], [0], 11.85],
        ['A code covers the shipping of free items', '5.1.0', 'USD', true, [20, 20, 20], 3.95, true, 0, [10], [10], 1.85],
        ['The tax removed equals what the last code covers', '5.2.9', 'USD', true, [30.95], 0, false, 0.96, [9.99, 20, 5], [9.99, 20, 0], 0],
        ['The tax removed equals what the last code covers, with the remainder the other way', '5.2.9', 'USD', true, [30.06], 0, false, 13.3, [16.76, 200], [16.76, 0], 0],
        ['Codes with a fraction of a yen don’t take the order below zero', '5.3.13', 'JPY', true, [110], 0, false, 10, [109.40, 0.40], [100, 0], 0],
        ['Codes that leave just under half a yen cover the order', '5.3.13', 'JPY', true, [16], 0, false, 0, [0.99, 13, 0.51, 13.10], [0.99, 13, 0.51, 1], 0],
        ['Codes that go just over an order don’t leave a yen to pay', '5.3.13', 'JPY', true, [311], 0, false, 0, [297.70, 6.50, 6.30, 238.60], [297.70, 6.50, 6.30, 0], 0],
        // Needs PHP 8.5 to catch PHP’s own rounding. PHP 8.2 and 8.3 get this one right.
        ['Codes that leave just under half a yen cover an order with tax removed', '5.3.13', 'JPY', true, [293], 0, false, 49, [16.60, 62.90, 293], [16.60, 62.90, 164], 0],
    ] as [$label, $minVersion, $currency, $includeShipping, $prices, $shipping, $free, $removedTax, $balances, $expected, $left]) {
        if (version_compare($commerce->getVersion(), $minVersion, '<')) {
            echo $label . ': SKIPPED, needs Commerce ' . $minVersion . "\n";

            continue;
        }

        $settings->includeShipping = $includeShipping;
        $store->setCurrency($currency);
        CoveredOrderCosts::$shipping = $shipping;
        CoveredOrderCosts::$free = $free;
        CoveredOrderRemovedTax::$amount = $removedTax;
        $storage->keys = [];

        $order = new Order(['number' => bin2hex(random_bytes(16)), 'storeId' => $store->id, 'suppressEmails' => true]);
        $order->setRecalculationMode(Order::RECALCULATION_MODE_ADJUSTMENTS_ONLY);

        foreach ($prices as $i => $price) {
            $lineItem = $commerce->getLineItems()->create($order, ['purchasableId' => $purchasableId, 'options' => ['line' => $i]]);
            $lineItem->setPrice($price);
            $lineItem->setPromotionalPrice(null);
            $order->addLineItem($lineItem);
        }

        foreach ($balances as $balance) {
            $code = new Code(['voucherId' => $voucherId, 'codeKey' => 'COVERED-ORDER-' . bin2hex(random_bytes(6)), 'originalAmount' => $balance, 'currentAmount' => $balance, 'enabled' => true]);

            if (!$elements->saveElement($code)) {
                throw new RuntimeException(json_encode($code->getErrors()));
            }

            $storage->keys[] = $code->codeKey;
        }

        try {
            if (!$elements->saveElement($order)) {
                throw new RuntimeException(json_encode($order->getErrors()));
            }
        } catch (Throwable $e) {
            throw new RuntimeException("Failed: {$label}: " . $e->getMessage(), 0, $e);
        }

        $amounts = array_map(static fn(OrderAdjustment $adjustment): float => round($adjustment->amount * -1, 2), $order->getAdjustmentsByType(GiftVoucherAdjuster::ADJUSTMENT_TYPE));
        check($label, array_values($amounts) == $expected && round($order->getTotalPrice(), 2) === round($left, 2));
    }
} finally {
    $settings->includeShipping = $originalIncludeShipping;
    $settings->registerAdjuster = $originalRegisterAdjuster;
    $store->setMinimumTotalPriceStrategy($originalStrategy);
    $store->setCurrency($originalCurrency);
    $transaction->rollBack();
}

echo "Covered order extra code fixture complete.\n";
