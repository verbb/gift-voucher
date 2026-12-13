<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// Checks that a queue worker can't send an order's emails until the order's codes have been created. The second
// process that holds the lock is this file, run again with `hold`.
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
use craft\commerce\queue\jobs\SendEmail;
use craft\helpers\App;
use craft\mutex\Mutex;
use craft\queue\jobs\UpdateSearchIndex;
use verbb\giftvoucher\elements\Code;
use yii\base\Event;
use yii\queue\ExecEvent;
use yii\queue\Queue;

if (($argv[1] ?? null) === 'hold') {
    $held = Craft::$app->getMutex()->acquire($argv[2]);
    echo $held ? "held\n" : "failed\n";
    sleep(2);
    Craft::$app->getMutex()->release($argv[2]);
    exit;
}

$failures = 0;

function check(string $name, bool $condition): void
{
    global $failures;
    $failures += $condition ? 0 : 1;
    echo $name . ': ' . ($condition ? 'PASS' : 'FAIL') . "\n";
}

// Another process sees locks from its own database connection.
$connection = clone Craft::$app->getDb();
$connection->close();
$otherProcess = new Mutex(['namePrefix' => Craft::$app->getMutex()->namePrefix, 'mutex' => ['db' => $connection] + App::dbMutexConfig()]);
$isLocked = static function(int $orderId) use ($otherProcess): bool {
    $lockName = 'giftVoucherOrderCodes:' . $orderId;

    if (!$otherProcess->mutex->acquire($otherProcess->namePrefix . $lockName)) {
        return true;
    }

    $otherProcess->mutex->release($otherProcess->namePrefix . $lockName);

    return false;
};

$commerce = Commerce::getInstance();
$transaction = Craft::$app->getDb()->beginTransaction();
$orders = [];

try {
    $seen = [];
    Event::on(Order::class, Order::EVENT_AFTER_COMPLETE_ORDER, static function(Event $event) use (&$seen, $isLocked): void {
        $seen[$event->sender->id] = [$isLocked($event->sender->id), (int)Code::find()->orderId($event->sender->id)->count()];
    }, null, false);

    foreach (['voucher' => $voucherId, 'product' => $purchasableId] as $type => $id) {
        $order = new Order(['number' => bin2hex(random_bytes(16)), 'storeId' => $commerce->getStores()->getPrimaryStore()->id, 'email' => 'email-code-timing@example.test', 'suppressEmails' => true]);
        $order->addLineItem($commerce->getLineItems()->create($order, ['purchasableId' => $id, 'qty' => 2]));

        if (!Craft::$app->getElements()->saveElement($order) || !$order->markAsComplete()) {
            throw new RuntimeException(json_encode($order->getErrors()));
        }

        $orders[$type] = $order->id;
    }

    check('Voucher order: emails wait while the codes don’t exist yet', $seen[$orders['voucher']] === [true, 0]);
    check('Voucher order: every code is created', (int)Code::find()->orderId($orders['voucher'])->count() === 2);
    check('Product order: emails don’t wait', $seen[$orders['product']] === [false, 0]);
} finally {
    $transaction->rollBack();
}

// Craft releases locks once the surrounding transaction ends.
check('Voucher order: emails can be sent once the codes exist', !$isLocked($orders['voucher']));

// The worker's side, with the lock held by another process for two seconds.
$run = static function(object $job, int $orderId): float {
    $process = proc_open([PHP_BINARY, __FILE__, 'hold', 'giftVoucherOrderCodes:' . $orderId], [1 => ['pipe', 'w']], $pipes);

    if (trim((string)fgets($pipes[1])) !== 'held') {
        throw new RuntimeException('The other process could not take the lock.');
    }

    $start = microtime(true);
    Craft::$app->getQueue()->trigger(Queue::EVENT_BEFORE_EXEC, new ExecEvent(['id' => '0', 'job' => $job, 'ttr' => 60, 'attempt' => 1]));
    $time = microtime(true) - $start;
    proc_close($process);

    return $time;
};
$email = new SendEmail(['orderId' => 999999999, 'orderData' => [], 'commerceEmailId' => 1, 'orderHistoryId' => 1]);
$time = $run($email, 999999999);
check('Worker: an order email waits for the codes', $time > 1 && $time < 10);
check('Worker: another order’s email doesn’t wait', $run($email, 999999998) < 1);
check('Worker: other jobs don’t wait', $run(new UpdateSearchIndex(['elementType' => Order::class, 'elementId' => 999999999]), 999999999) < 1);

// A queue run by the request that's completing the order can't wait for itself.
Craft::$app->getMutex()->acquire('giftVoucherOrderCodes:999999999');
$start = microtime(true);
Craft::$app->getQueue()->trigger(Queue::EVENT_BEFORE_EXEC, new ExecEvent(['id' => '0', 'job' => $email, 'ttr' => 60, 'attempt' => 1]));
check('Same process: the email doesn’t wait for itself', microtime(true) - $start < 1);
check('Same process: the lock is kept', $isLocked(999999999));

exit($failures ? 1 : 0);
