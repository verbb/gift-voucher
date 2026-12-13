<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
// Checks that the voucher codes index loads the Order column's orders together, not with a query per row.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use verbb\giftvoucher\elements\Code;
use yii\log\Logger;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

// Count order queries from the query log, whether or not devMode is on.
$db = Craft::$app->getDb();
$db->enableProfiling = true;
$db->getSchema()->getTableSchema('{{%commerce_orders}}');
$logger = Craft::getLogger();
$logger->flushInterval = 0;
$orderQueries = static function(callable $callback) use ($logger): array {
    $start = count($logger->messages);
    $result = $callback();
    $count = 0;
    foreach (array_slice($logger->messages, $start) as $message) {
        if ($message[1] === Logger::LEVEL_PROFILE_BEGIN && $message[2] === 'yii\db\Command::query' && str_starts_with(ltrim($message[0]), 'SELECT') && str_contains($message[0], 'commerce_orders')) {
            $count++;
        }
    }
    return [$result, $count];
};

$transaction = $db->beginTransaction();
try {
    $storeId = Commerce::getInstance()->getStores()->getPrimaryStore()->id;
    $codeIds = [];
    $orderUrls = [];
    for ($i = 0; $i < 5; $i++) {
        $order = new Order(['number' => bin2hex(random_bytes(16)), 'storeId' => $storeId]);
        if (!Craft::$app->getElements()->saveElement($order)) {
            throw new RuntimeException(json_encode($order->getErrors()));
        }
        $code = new Code([
            'voucherId' => $voucherId,
            'orderId' => $order->id,
            'codeKey' => 'CODES-INDEX-' . bin2hex(random_bytes(6)),
            'originalAmount' => 10,
            'currentAmount' => 10,
            'enabled' => true,
        ]);
        if (!Craft::$app->getElements()->saveElement($code)) {
            throw new RuntimeException(json_encode($code->getErrors()));
        }
        $codeIds[] = $code->id;
        $orderUrls[] = $order->getCpEditUrl();
    }
    // One code without an order still shows a dash.
    $code = new Code(['voucherId' => $voucherId, 'codeKey' => 'CODES-INDEX-' . bin2hex(random_bytes(6)), 'originalAmount' => 10, 'currentAmount' => 10, 'enabled' => true]);
    if (!Craft::$app->getElements()->saveElement($code)) {
        throw new RuntimeException(json_encode($code->getErrors()));
    }
    $codeIds[] = $code->id;

    // Prepare the query for the Order column the way the element index does, then render the column.
    [$html, $queries] = $orderQueries(static function() use ($codeIds): array {
        $query = Code::find()->id($codeIds)->status(null)->orderBy(['elements.id' => SORT_ASC]);
        (new ReflectionMethod(Code::class, 'prepElementQueryForTableAttribute'))->invoke(null, $query, 'orderLink');
        return array_map(static fn(Code $code): string => $code->getAttributeHtml('orderLink'), $query->all());
    });

    check('Order column: one order query for all rows', $queries <= 1);
    foreach ($orderUrls as $index => $url) {
        check('Order column: row ' . $index . ' links to its order', str_contains($html[$index], htmlspecialchars($url)));
    }
    check('Order column: a code without an order shows a dash', $html[5] === '-');
} finally {
    $transaction->rollBack();
}

echo "Codes index fixture complete.\n";
