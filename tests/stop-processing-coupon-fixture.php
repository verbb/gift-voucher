<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
// Checks that the `stopProcessing` setting drops voucher adjustments for a stop-processing discount's coupon
// in any letter case, as Commerce matches coupon codes case-insensitively, and whichever store is the current one, but only
// when the coupon gives the order something.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\commerce\Plugin as Commerce;
use craft\commerce\adjusters\Discount as DiscountAdjuster;
use craft\commerce\elements\Order;
use craft\commerce\elements\conditions\orders\TotalPriceConditionRule;
use craft\commerce\enums\LineItemType;
use craft\commerce\models\Coupon;
use craft\commerce\models\Discount;
use craft\commerce\models\OrderAdjustment;
use craft\commerce\models\Store;
use craft\commerce\services\Stores;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\adjusters\GiftVoucherAdjuster;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\storage\Session;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

$plugin = GiftVoucher::$plugin;
$commerce = Commerce::getInstance();
$settings = $plugin->getSettings();
$originalStopProcessing = $settings->stopProcessing;
$originalStorage = $plugin->getCodeStorage();
$originalStores = $commerce->getStores();
$storage = new class extends Session {
    public array $keys = [];

    public function getCodeKeys(Order $order): array
    {
        return $this->keys;
    }
};
$plugin->set('codeStorage', $storage);
$settings->stopProcessing = true;

// Keep the discount, coupon and voucher code inside one rollback.
$transaction = Craft::$app->getDb()->beginTransaction();
try {
    $store = $commerce->getStores()->getPrimaryStore();
    $couponCode = 'GVSTOP' . strtoupper(bin2hex(random_bytes(4)));

    // Commerce before 5.2 always requires the coupon when a discount has one.
    $requireCoupon = property_exists(Discount::class, 'requireCouponCode') ? ['requireCouponCode' => true] : [];

    $discount = new Discount();
    $discount->storeId = $store->id;
    $discount->name = 'Gift Voucher stop-processing fixture';
    $discount->enabled = true;
    $discount->stopProcessing = true;
    $discount->percentDiscount = -0.1;
    $discount->percentageOffSubject = 'original';
    $discount->allPurchasables = true;
    $discount->allCategories = true;
    $discount->couponFormat = '######';
    Craft::configure($discount, $requireCoupon);
    $discount->setCoupons([new Coupon(['code' => $couponCode])]);
    if (!$commerce->getDiscounts()->saveDiscount($discount)) {
        throw new RuntimeException(json_encode($discount->getErrors()));
    }

    $code = new Code([
        'voucherId' => $voucherId,
        'codeKey' => 'STOP-PROCESSING-' . bin2hex(random_bytes(8)),
        'originalAmount' => 50,
        'currentAmount' => 50,
        'enabled' => true,
    ]);
    if (!Craft::$app->getElements()->saveElement($code)) {
        throw new RuntimeException(json_encode($code->getErrors()));
    }
    $storage->keys = [$code->codeKey];

    // Run Commerce's discount adjuster, then the voucher adjuster, on one 50 custom item.
    // `$existing` is what Commerce put on the order first.
    $adjust = static function(?string $orderCoupon, bool $promotable = true, bool $shippable = true, array $existing = []) use ($commerce, $store): array {
        $order = new Order(['storeId' => $store->id, 'couponCode' => $orderCoupon]);
        $item = $commerce->getLineItems()->create($order, ['sku' => 'STOP-PROCESSING', 'description' => 'Stop processing fixture', 'price' => 50, 'qty' => 1], LineItemType::Custom);
        $item->setIsPromotable($promotable);
        $item->setIsShippable($shippable);
        $order->setLineItems([$item]);
        $order->setAdjustments(array_map(static fn(string $type, float $amount): OrderAdjustment => new OrderAdjustment(['type' => $type, 'name' => 'Fixture', 'description' => '', 'amount' => $amount, 'included' => false, 'sourceSnapshot' => []]), array_keys($existing), $existing));
        $order->setAdjustments([...$order->getAdjustments(), ...(new DiscountAdjuster())->adjust($order)]);
        $before = $order->getAdjustments();
        $adjustments = (new GiftVoucherAdjuster())->adjust($order);
        check('The order keeps its adjustments', $order->getAdjustments() === $before);
        return $adjustments;
    };
    $newCoupon = static function(array $attributes) use ($commerce, $store, $requireCoupon): string {
        $coupon = 'GVSTOP' . strtoupper(bin2hex(random_bytes(4)));
        $discount = new Discount($attributes + $requireCoupon + ['storeId' => $store->id, 'name' => 'Gift Voucher ' . $coupon, 'enabled' => true, 'stopProcessing' => true, 'percentageOffSubject' => 'original', 'allPurchasables' => true, 'allCategories' => true, 'couponFormat' => '######']);
        $discount->setCoupons([new Coupon(['code' => $coupon])]);
        if (!$commerce->getDiscounts()->saveDiscount($discount)) {
            throw new RuntimeException(json_encode($discount->getErrors()));
        }
        return $coupon;
    };

    check('No coupon: the voucher adjustment applies', count($adjust(null)) === 1);
    check('Unrelated coupon: the voucher adjustment applies', count($adjust('NOT-' . $couponCode)) === 1);
    check('Stop-processing coupon as stored: no voucher adjustment', $adjust($couponCode) === []);
    check('Stop-processing coupon in lower case: no voucher adjustment', $adjust(strtolower($couponCode)) === []);
    check('Stop-processing coupon in mixed case: no voucher adjustment', $adjust(ucfirst(strtolower($couponCode))) === []);

    // In the control panel, the current store is the primary site's, whichever store the order belongs to. This one has
    // no discounts.
    $commerce->set('stores', new class () extends Stores {
        public function getCurrentStore(): Store
        {
            return new Store(['id' => 999999]);
        }

        // Commerce 5.1 looks the current store up by its ID when it makes a line item.
        public function getStoreById(int $id): ?Store
        {
            return $id === 999999 ? $this->getPrimaryStore() : parent::getStoreById($id);
        }
    });
    check('Order from another store: no voucher adjustment', $adjust($couponCode) === []);
    $commerce->set('stores', $originalStores);

    // Commerce keeps these coupons on the order, but they give it nothing.
    check('Item the coupon can’t discount: the voucher adjustment applies', count($adjust($couponCode, promotable: false)) === 1);
    check('Minimum total not met: the voucher adjustment applies', count($adjust($newCoupon(['percentDiscount' => -0.1, 'purchaseTotal' => 100]))) === 1);
    check('Minimum total met: no voucher adjustment', $adjust($newCoupon(['percentDiscount' => -0.1, 'purchaseTotal' => 50])) === []);
    check('Minimum quantity not met: the voucher adjustment applies', count($adjust($newCoupon(['percentDiscount' => -0.1, 'purchaseQty' => 2]))) === 1);

    // Free shipping isn't an adjustment, but still counts as something the coupon gave.
    foreach (['order' => 'hasFreeShippingForOrder', 'matching items' => 'hasFreeShippingForMatchingItems'] as $name => $attribute) {
        $freeShipping = $newCoupon([$attribute => true]);
        check("Free shipping for the $name: no voucher adjustment", $adjust($freeShipping) === []);
        check("Free shipping for the $name, nothing to ship: the voucher adjustment applies", count($adjust($freeShipping, shippable: false)) === 1);
        check("Free shipping for the $name, minimum total not met: the voucher adjustment applies", count($adjust($newCoupon([$attribute => true, 'purchaseTotal' => 100]))) === 1);

        // Commerce decides on free shipping before the order has any adjustments, so its total is 50 at that point.
        $minimumPrice = static fn(int $amount): array => ['orderCondition' => ['storeId' => $store->id, 'conditionRules' => [['class' => TotalPriceConditionRule::class, 'operator' => '>=', 'value' => (string)$amount]]]];
        check("Free shipping for the $name, total price only met with shipping: the voucher adjustment applies", count($adjust($newCoupon([$attribute => true] + $minimumPrice(55)), existing: ['shipping' => 10])) === 1);
        check("Free shipping for the $name, total price met before another discount: no voucher adjustment", $adjust($newCoupon([$attribute => true] + $minimumPrice(50)), existing: ['discount' => -5]) === []);
    }

    $settings->stopProcessing = false;
    check('Setting off: the voucher adjustment applies with the coupon', count($adjust(strtolower($couponCode))) === 1);
} finally {
    $settings->stopProcessing = $originalStopProcessing;
    $commerce->set('stores', $originalStores);
    $plugin->set('codeStorage', $originalStorage);
    $transaction->rollBack();
}
