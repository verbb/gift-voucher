<?php
// Run against a development Craft application with Commerce and Gift Voucher installed, and a working cache.
// Checks that the control panel's list of codes and cached templates show a code's new balance once an order has redeemed it,
// or had value returned to it, and that both count as updating the code.
// It has to commit, so it isn't rolled back. It permanently deletes the code and orders it creates, even if it stops part way.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');

if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\base\ElementInterface;
use craft\cache\ElementQueryTagDependency;
use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\commerce\models\OrderAdjustment;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\Db;
use craft\services\Elements;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\services\Redemptions;
use yii\base\Event;

$failures = 0;

function check(string $name, bool $condition): void
{
    global $failures;
    $failures += $condition ? 0 : 1;
    echo $name . ': ' . ($condition ? 'PASS' : 'FAIL') . "\n";
}

$db = Craft::$app->getDb();
$elements = Craft::$app->getElements();
$reservations = GiftVoucher::$plugin->getReservations();
$save = static function(ElementInterface $element) use ($elements): void {
    if (!$elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
};
$code = new Code([
    'voucherId' => $voucherId,
    'codeKey' => 'CACHE-' . strtoupper(bin2hex(random_bytes(6))),
    'originalAmount' => 50,
    'currentAmount' => 50,
    'enabled' => true,
]);
$save($code);
$created = [$code];
// Running this again only deletes what's left.
$cleanUp = static function() use (&$created, $code, $db, $elements): void {
    while ($transaction = $db->getTransaction()) {
        $transaction->rollBack();
    }

    // A code with value held can't be deleted. A failed redemption leaves its hold, and so does stopping before one.
    Db::delete('{{%giftvoucher_reservations}}', ['codeId' => $code->id]);
    Db::delete('{{%giftvoucher_redemptions}}', ['codeId' => $code->id]);

    while ($element = array_shift($created)) {
        $error = '';

        try {
            $isDeleted = !$element->id || $elements->deleteElement($element, true);
        } catch (Throwable $e) {
            $isDeleted = false;
            $error = " ({$e->getMessage()})";
        }

        if (!$isDeleted) {
            check("Clean-up: element {$element->id} is deleted{$error}", false);
        }
    }
};
// A fatal error skips the finally block. The code has its ID by now, so this can't match rows that have lost theirs.
register_shutdown_function($cleanUp);

try {
    // Save the order with this much of the code used, as recalculating it would.
    $useCode = static function(Order $order, float $amount) use ($code, $save): void {
        $adjustment = new OrderAdjustment(['type' => 'voucher', 'name' => 'Gift Voucher', 'description' => '', 'amount' => $amount * -1, 'included' => false, 'sourceSnapshot' => ['id' => $code->id, 'codeKey' => $code->codeKey]]);
        $adjustment->setOrder($order);
        $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
        $order->setAdjustments([$adjustment]);
        $save($order);
    };
    // Marked as completed here so that no stock, emails or customers are involved.
    $newOrder = static function(float $amount) use (&$created, $useCode): Order {
        $order = new Order(['number' => bin2hex(random_bytes(16)), 'storeId' => Commerce::getInstance()->getStores()->getPrimaryStore()->id, 'isCompleted' => true, 'dateOrdered' => new DateTime()]);
        // Ahead of the code, and before saving it in case that stops part way.
        array_unshift($created, $order);
        $useCode($order, $amount);

        return $order;
    };
    $balance = static fn(): float => (float)(new Query())->select('currentAmount')->from('{{%giftvoucher_codes}}')->where(['id' => $code->id])->scalar();
    // The balance in the list, cached as Element::indexHtml() does it, then in a lookup by ID, which has the same tags in a
    // template's cache. Neither filters by status, as that puts the current time in the query and it's never read from the cache.
    $cached = static function() use ($code): array {
        $list = Code::find()->status(null)->orderBy(['elements.id' => SORT_DESC])->limit(100);
        $list->cache(dependency: new ElementQueryTagDependency($list, ['tags' => ['element-index-query', 'element-index-query::' . Code::class]]));
        $lookup = Code::find()->id($code->id)->status(null);
        $lookup->cache(dependency: new ElementQueryTagDependency($lookup));

        return array_map(static fn(array $codes): ?float => array_column($codes, 'currentAmount', 'id')[$code->id] ?? null, [$list->all(), $lookup->all()]);
    };

    // Make it a code that was last updated a month ago, then look for it with the documented query.
    $age = static fn(): int => Db::update(Table::ELEMENTS, ['dateUpdated' => Db::prepareDateForDb(new DateTime('-30 days'))], ['id' => $code->id], [], false);
    $lastWeek = (new DateTime('1 week ago'))->format(DateTime::ATOM);
    $isUpdated = static fn(): bool => Code::find()->id($code->id)->status(null)->dateUpdated(">= {$lastWeek}")->exists();

    $order = $newOrder(20);
    $age();
    check('The list and lookup start with the full balance', $cached() === [50.0, 50.0]);
    $reservations->reserveOrder($order);
    check('Held: the code isn’t updated', !$isUpdated());
    $reservations->redeemOrder($order);
    check('Redeemed: the code is updated', $isUpdated());
    check('Redeemed: the list and lookup have the new balance', $balance() === 30.0 && $cached() === [30.0, 30.0]);

    // Craft saves the order in a transaction, so the value is returned in one inside it. This one is around both.
    $age();
    $transaction = $db->beginTransaction();
    $useCode($order, 5);
    check('Reduced order: the code isn’t updated until everything is committed', !$isUpdated());
    check('Reduced order: the caches are kept until everything is committed', $balance() === 45.0 && $cached() === [30.0, 30.0]);
    $transaction->commit();
    check('Reduced order: the code is updated', $isUpdated());
    check('Reduced order: the list and lookup have the returned value', $cached() === [45.0, 45.0]);

    $order = $newOrder(10);
    $isCalled = false;
    $fail = static function() use (&$isCalled): void {
        $isCalled = true;

        throw new RuntimeException('Fixture failure');
    };
    $redeem = static function(string $class, string $event) use ($fail, $order, $reservations): bool {
        Event::on($class, $event, $fail);

        try {
            $reservations->redeemOrder($order);

            return true;
        } catch (RuntimeException $e) {
            return $e->getMessage() !== 'Fixture failure' ? throw $e : false;
        } finally {
            Event::off($class, $event, $fail);
        }
    };
    check('Failed redemption: the balance is unchanged everywhere', !$redeem(Redemptions::class, Redemptions::EVENT_BEFORE_SAVE_REDEMPTION) && $balance() === 45.0 && $cached() === [45.0, 45.0]);
    // The balance is committed by the time the caches are cleared, so the caller mustn't see an error.
    $isCalled = false;
    check('Failed cache listener: the order is still redeemed', $redeem(Elements::class, Elements::EVENT_INVALIDATE_CACHES) && $isCalled && $balance() === 35.0);
} finally {
    $cleanUp();
}

exit($failures ? 1 : 0);
