<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
// Checks that the voucher codes index loads the Order, Voucher and Voucher Type columns' elements together, not with a query per row.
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
use verbb\giftvoucher\elements\Voucher;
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
$countQueries = static function(callable $callback, string $search) use ($logger): array {
    $start = count($logger->messages);
    $result = $callback();
    $count = 0;
    foreach (array_slice($logger->messages, $start) as $message) {
        if ($message[1] === Logger::LEVEL_PROFILE_BEGIN && $message[2] === 'yii\db\Command::query' && str_starts_with(ltrim($message[0]), 'SELECT') && str_contains($message[0], $search)) {
            $count++;
        }
    }
    return [$result, $count];
};
$orderQueries = static fn(callable $callback): array => $countQueries($callback, 'commerce_orders');
// Code queries join the vouchers table as well, but only voucher queries select this column.
$voucherQueries = static fn(callable $callback): array => $countQueries($callback, 'customAmount');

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

    // Only someone who can open orders gets links to them.
    Craft::$app->getUser()->setIdentity(new craft\elements\User(['admin' => true]));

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

    // The index shows vouchers of every status, so none of them may need a query of their own.
    $typeId = Voucher::find()->id($voucherId)->status(null)->one()->typeId;
    foreach (['live' => [], 'expired' => ['expiryDate' => new DateTime('-1 day')], 'disabled' => ['enabled' => false]] as $status => $config) {
        $voucher = new Voucher($config + [
            'typeId' => $typeId,
            'title' => 'Codes index ' . $status,
            'sku' => 'CODES-INDEX-' . bin2hex(random_bytes(6)),
            'price' => 10,
            'enabled' => true,
            'postDate' => new DateTime('-2 days'),
            'taxCategoryId' => Commerce::getInstance()->getTaxCategories()->getDefaultTaxCategory()->id,
            'shippingCategoryId' => Commerce::getInstance()->getShippingCategories()->getDefaultShippingCategory($storeId)->id,
        ]);
        if (!Craft::$app->getElements()->saveElement($voucher)) {
            throw new RuntimeException(json_encode($voucher->getErrors()));
        }
        $ids = [];
        for ($i = 0; $i < 5; $i++) {
            $code = new Code(['voucherId' => $voucher->id, 'codeKey' => 'CODES-INDEX-' . bin2hex(random_bytes(6)), 'originalAmount' => 10, 'currentAmount' => 10, 'enabled' => true]);
            if (!Craft::$app->getElements()->saveElement($code)) {
                throw new RuntimeException(json_encode($code->getErrors()));
            }
            $ids[] = $code->id;
        }

        foreach ([['voucher'], ['voucherType'], ['voucher', 'voucherType']] as $attributes) {
            [$rows, $queries] = $voucherQueries(static function() use ($ids, $attributes): array {
                $query = Code::find()->id($ids)->status(null);
                foreach ($attributes as $attribute) {
                    (new ReflectionMethod(Code::class, 'prepElementQueryForTableAttribute'))->invoke(null, $query, $attribute);
                }

                return array_map(static fn(Code $code): array => array_map(static fn(string $attribute): string => $code->getAttributeHtml($attribute), $attributes), $query->all());
            });
            $label = implode(' and ', $attributes) . ', ' . $status . ' voucher';
            check($label . ': one voucher query for all rows', $queries === 1);
            check($label . ': every row has its value', count($rows) === 5 && !array_filter($rows, static fn(array $row): bool => (bool)array_filter($row, static fn(string $html): bool => in_array(trim($html), ['', '-', '?'], true))));
        }
    }
} finally {
    $transaction->rollBack();
}

echo "Codes index fixture complete.\n";
