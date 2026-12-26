<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// Runs the uninstall migration with the steps that drop tables, foreign keys and project config replaced, so none of them
// happen, and checks that vouchers and codes are deleted before those steps would run.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');

if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\commerce\elements\Order;
use craft\commerce\Plugin as Commerce;
use craft\commerce\services\Purchasables;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\migrations\Install;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

$codeCount = 5000;
$types = [Voucher::class, Code::class];
$elements = Craft::$app->getElements();
$commerce = Commerce::getInstance();
$projectConfig = Craft::$app->getProjectConfig();
$originalReadOnly = $projectConfig->readOnly;
$save = static function($element) use ($elements) {
    if (!$elements->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }

    return $element;
};

$transaction = Craft::$app->getDb()->beginTransaction();
try {
    $sku = 'UNINSTALL-' . strtoupper(bin2hex(random_bytes(4)));
    $voucher = Voucher::find()->id($voucherId)->status(null)->one();
    $voucher = $elements->duplicateElement($voucher, ['sku' => $sku, 'title' => $sku, 'slug' => strtolower($sku), 'enabled' => true]);
    $trashed = $elements->duplicateElement($voucher, ['sku' => $sku . '-T', 'title' => $sku . '-T', 'slug' => strtolower($sku) . '-t']);
    $elements->deleteElement($trashed);
    $save(new Code(['voucherId' => $voucher->id, 'codeKey' => $sku . '-CODE', 'originalAmount' => 10, 'currentAmount' => 10, 'enabled' => true]));

    // Add enough codes to stand in for a large store, without saving each one as an element.
    $rows = [];
    for ($i = 0; $i < $codeCount; $i++) {
        $rows[] = [Code::class, true, false, StringHelper::UUID()];
    }
    $lastId = (int)(new Query())->from('{{%elements}}')->max('[[id]]');
    Db::batchInsert('{{%elements}}', ['type', 'enabled', 'archived', 'uid'], $rows);
    $ids = (new Query())->select('id')->from('{{%elements}}')->where(['and', ['type' => Code::class], ['>', 'id', $lastId]])->column();
    Db::batchInsert('{{%giftvoucher_codes}}', ['id', 'voucherId', 'codeKey', 'originalAmount', 'currentAmount'], array_map(static fn($id): array => [$id, $voucher->id, "$sku-$id", 10, 10], $ids));

    $newOrder = static function(string $email) use ($commerce, $voucher, $save): Order {
        $order = $save(new Order([
            'number' => bin2hex(random_bytes(16)),
            'storeId' => $commerce->getStores()->getPrimaryStore()->id,
            'email' => $email,
            'suppressEmails' => true,
        ]));
        $item = $commerce->getLineItems()->create($order, ['purchasableId' => $voucher->id]);
        $item->setPrice(25);
        $item->setPromotionalPrice(null);
        $order->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
        $order->addLineItem($item);

        return $save($order);
    };
    $completed = $newOrder('uninstall-completed@example.test');
    Db::update('{{%commerce_orders}}', ['isCompleted' => true, 'dateOrdered' => Db::prepareDateForDb(new DateTime())], ['id' => $completed->id]);
    $cart = $newOrder('uninstall-cart@example.test');

    $row = static fn(string $table, array $where): array => (new Query())->from($table)->where($where)->one() ?: [];
    $itemBefore = $row('{{%commerce_lineitems}}', ['orderId' => $completed->id]);
    $orderBefore = $row('{{%commerce_orders}}', ['id' => $completed->id]);
    $ours = static fn(): int => (int)(new Query())->from('{{%elements}}')->where(['type' => $types])->count();
    $others = static fn(): array => (new Query())->select(['type', 'total' => 'COUNT(*)'])->from('{{%elements}}')->where(['not', ['type' => $types]])->groupBy('type')->orderBy('type')->all();
    $othersBefore = $others();
    check('Setup: the voucher, the trashed voucher and the codes exist', $ours() >= $codeCount + 3 && (int)$itemBefore['purchasableId'] === $voucher->id);

    // A dropped table can't be rolled back on MySQL, so also refuse the calls that the replaced steps would have made.
    $install = new class($ours) extends Install {
        public array $steps = [];

        public function __construct(private Closure $count)
        {
            parent::__construct();
        }

        public function dropProjectConfig(): void
        {
            $this->steps['dropProjectConfig'] = ($this->count)();
        }

        public function dropForeignKeys(): void
        {
            $this->steps['dropForeignKeys'] = ($this->count)();
        }

        public function dropTables(): void
        {
            $this->steps['dropTables'] = ($this->count)();
        }

        public function dropTableIfExists(string $table): void
        {
            throw new RuntimeException("Refused to drop $table.");
        }

        public function dropForeignKeyIfExists(string $table, array|string $columns): void
        {
            throw new RuntimeException("Refused to drop a foreign key on $table.");
        }
    };
    $projectConfig->readOnly = true;
    $start = microtime(true);
    ob_start();
    try {
        $install->safeDown();
    } finally {
        ob_end_clean();
        $projectConfig->readOnly = $originalReadOnly;
    }
    printf("Deleted in %.2f seconds.\n", microtime(true) - $start);
    // Commerce remembers purchasables for the rest of the request, so start with a fresh service as the next request would.
    $commerce->set('purchasables', new Purchasables());

    check('Nothing was dropped, so everything can still be rolled back', Craft::$app->getDb()->getMasterPdo()->inTransaction());
    check('Vouchers and codes are gone, trashed ones included', $ours() === 0);
    check('They go before anything is dropped', $install->steps === ['dropProjectConfig' => 0, 'dropForeignKeys' => 0, 'dropTables' => 0]);
    check('The SKUs are free in Commerce', !(new Query())->from('{{%commerce_purchasables}}')->where(['sku' => [$sku, $sku . '-T']])->exists());
    check('Every other element is still there', $others() === $othersBefore);

    $itemAfter = $row('{{%commerce_lineitems}}', ['orderId' => $completed->id]);
    check('Completed order: the line item only loses its link to the voucher', $itemAfter === array_merge($itemBefore, ['purchasableId' => null]));
    check('Completed order: the order row is unchanged', $row('{{%commerce_orders}}', ['id' => $completed->id]) === $orderBefore);
    $loaded = Order::find()->id($completed->id)->status(null)->one();
    check('Completed order: it still loads with its line item', count($loaded->getLineItems()) === 1 && $loaded->getLineItems()[0]->getPurchasable() === null && $loaded->getLineItems()[0]->getSku() === $sku);

    $loaded = Order::find()->id($cart->id)->status(null)->one();
    $loaded->setRecalculationMode(Order::RECALCULATION_MODE_ALL);
    $loaded->recalculate();
    check('Cart: recalculating removes the voucher', $loaded->getLineItems() === []);
} finally {
    $transaction->rollBack();
}

echo "Uninstall elements fixture complete.\n";
