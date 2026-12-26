<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\commerce\Plugin as Commerce;
use craft\commerce\db\Table;
use craft\commerce\elements\Order;
use craft\commerce\models\Coupon;
use craft\commerce\models\Discount;
use craft\commerce\models\OrderAdjustment;
use craft\helpers\Db;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\adjusters\GiftVoucherAdjuster;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\storage\Session;
use yii\log\Logger;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

$plugin = GiftVoucher::$plugin;
$commerce = Commerce::getInstance();
$storage = new class extends Session {
    public array $keys = [];

    public function getCodeKeys(Order $order): array
    {
        return $this->keys;
    }
};
$plugin->set('codeStorage', $storage);
// The setting defaults to on. Force it in memory only, so the site's saved settings are untouched.
$plugin->getSettings()->stopProcessing = true;

// Count coupon queries from the query log, whether or not devMode is on.
$db = Craft::$app->getDb();
$db->enableProfiling = true;
$logger = Craft::getLogger();
$logger->flushInterval = 0;
$couponQueries = static function(callable $callback) use ($logger): array {
    $start = count($logger->messages);
    $result = $callback();
    $count = 0;
    foreach (array_slice($logger->messages, $start) as $message) {
        if ($message[1] === Logger::LEVEL_PROFILE_BEGIN && $message[2] === 'yii\db\Command::query' && str_contains($message[0], 'commerce_coupons')) {
            $count++;
        }
    }
    return [$result, $count];
};

$transaction = $db->beginTransaction();
try {
    $suffix = strtoupper(bin2hex(random_bytes(4)));
    $storeId = $commerce->getStores()->getPrimaryStore()->id;
    $newDiscount = static function(string $name, bool $stopProcessing, string $couponCode, int $extraCoupons) use ($commerce, $storeId, $suffix): Discount {
        $discount = new Discount([
            'storeId' => $storeId,
            'name' => $name . ' ' . $suffix,
            'enabled' => true,
            'stopProcessing' => $stopProcessing,
        ]);
        $discount->setCoupons([new Coupon(['code' => $couponCode])]);
        if (!$commerce->getDiscounts()->saveDiscount($discount)) {
            throw new RuntimeException(json_encode($discount->getErrors()));
        }
        // Generated single-use coupons, the case that made each recalculation load every coupon
        $rows = [];
        for ($i = 1; $i <= $extraCoupons; $i++) {
            $rows[] = [sprintf('%s-%s-%05d', $couponCode, 'BULK', $i), $discount->id, 0, 1];
        }
        if ($rows) {
            Db::batchInsert(Table::COUPONS, ['code', 'discountId', 'uses', 'maxUses'], $rows);
        }
        return $discount;
    };
    $discountA = $newDiscount('Stop processing fixture A', true, 'GV-STOP-A-' . $suffix, 500);
    $discountB = $newDiscount('Stop processing fixture B', true, 'GV-STOP-B-' . $suffix, 500);
    $keepDiscount = $newDiscount('Keep processing fixture', false, 'GV-KEEP-' . $suffix, 0);

    $code = new Code([
        'voucherId' => $voucherId,
        'codeKey' => 'STOP-PROCESSING-' . $suffix,
        'originalAmount' => 50,
        'currentAmount' => 50,
        'enabled' => true,
    ]);
    if (!Craft::$app->getElements()->saveElement($code)) {
        throw new RuntimeException(json_encode($code->getErrors()));
    }
    $storage->keys = [$code->codeKey];

    // An unsaved, empty cart still gets a (zero) voucher adjustment unless a stop-processing coupon removes it.
    $adjust = static function(?string $couponCode, ?Discount $discount = null) use ($couponQueries, $storeId): array {
        $order = new Order(['storeId' => $storeId, 'number' => bin2hex(random_bytes(16))]);
        $order->couponCode = $couponCode;

        // The setting only blocks vouchers when the coupon took something off, so add what Commerce would have.
        if ($discount) {
            $order->setAdjustments([new OrderAdjustment(['type' => 'discount', 'name' => $discount->name, 'amount' => 0, 'sourceSnapshot' => ['discountUseId' => $discount->id]])]);
        }

        return $couponQueries(static fn() => (new GiftVoucherAdjuster())->adjust($order));
    };

    [$adjustments, $queries] = $adjust(null);
    check('No coupon: voucher applies', count($adjustments) === 1);
    check('No coupon: no coupon queries', $queries === 0);

    [$adjustments, $queries] = $adjust('GV-STOP-A-' . $suffix, $discountA);
    check('Stop-processing coupon: voucher removed', $adjustments === []);
    check('Stop-processing coupon: at most one coupon query', $queries <= 1);

    [$adjustments] = $adjust('GV-STOP-B-' . $suffix . '-BULK-00250', $discountB);
    check('Generated stop-processing coupon: voucher removed', $adjustments === []);

    [$adjustments, $queries] = $adjust('GV-KEEP-' . $suffix, $keepDiscount);
    check('Other discount coupon: voucher applies', count($adjustments) === 1);
    check('Other discount coupon: at most one coupon query', $queries <= 1);

    [$adjustments] = $adjust('GV-UNKNOWN-' . $suffix);
    check('Unknown coupon: voucher applies', count($adjustments) === 1);

    $plugin->getSettings()->stopProcessing = false;
    [$adjustments, $queries] = $adjust('GV-STOP-A-' . $suffix, $discountA);
    check('Setting off: voucher applies with a stop-processing coupon', count($adjustments) === 1);
    check('Setting off: no coupon queries', $queries === 0);
} finally {
    $transaction->rollBack();
}

echo "Stop processing fixture complete.\n";
