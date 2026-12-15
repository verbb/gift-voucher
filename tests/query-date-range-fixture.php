<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. It creates three vouchers of the
// test voucher's type and three codes inside a transaction, sets their dates and rolls everything back.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');

if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\db\Table;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\Voucher;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }

    echo $name . ": PASS\n";
}

$db = Craft::$app->getDb();
$transaction = $db->beginTransaction();

try {
    $source = Voucher::find()->id($voucherId)->status(null)->one();
    check('The test voucher exists', $source !== null);

    $voucherIds = [];
    $codeIds = [];
    $suffix = strtoupper(bin2hex(random_bytes(4)));

    foreach ([1, 2, 3] as $i) {
        $voucher = new Voucher([
            'typeId' => $source->typeId,
            'title' => 'Date range fixture ' . $i,
            'sku' => 'DATE-RANGE-' . $suffix . '-' . $i,
            'price' => 10,
            'taxCategoryId' => $source->taxCategoryId,
            'shippingCategoryId' => $source->shippingCategoryId,
        ]);
        $code = new Code(['codeKey' => 'DATERANGE' . $suffix . $i, 'originalAmount' => 10, 'currentAmount' => 10, 'enabled' => true]);

        if (!Craft::$app->getElements()->saveElement($voucher)) {
            throw new RuntimeException(json_encode($voucher->getErrors()));
        }

        $code->voucherId = $voucher->id;

        if (!Craft::$app->getElements()->saveElement($code)) {
            throw new RuntimeException(json_encode($code->getErrors()));
        }

        $voucherIds[] = $voucher->id;
        $codeIds[] = $code->id;
    }

    // One in January, one in February and one in March.
    foreach (['2020-01-15 12:00:00', '2020-02-15 12:00:00', '2020-03-15 12:00:00'] as $i => $date) {
        $db->createCommand()->update('{{%giftvoucher_vouchers}}', ['postDate' => $date], ['id' => $voucherIds[$i]])->execute();
        $db->createCommand()->update(Table::ELEMENTS, ['dateCreated' => $date], ['id' => $codeIds[$i]])->execute();
    }

    $vouchers = fn() => Voucher::find()->id($voucherIds)->status(null);
    $codes = fn() => Code::find()->id($codeIds)->status(null);

    check('Vouchers after a date', count($vouchers()->after('2020-02-01')->ids()) === 2);
    check('Vouchers before a date', count($vouchers()->before('2020-03-01')->ids()) === 2);
    check('Vouchers after one date and before another are only those in between', $vouchers()->after('2020-02-01')->before('2020-03-01')->ids() === [$voucherIds[1]]);
    check('The range works in either order', $vouchers()->before('2020-03-01')->after('2020-02-01')->ids() === [$voucherIds[1]]);
    check('The range works with DateTime objects', Voucher::find()->id($voucherIds)->status(null)->after(new DateTime('2020-02-01'))->before(new DateTime('2020-03-01'))->ids() === [$voucherIds[1]]);
    check('A range with nothing in it returns nothing', $vouchers()->after('2020-03-20')->before('2020-04-01')->ids() === []);
    check('postDate and after both narrow the results', $vouchers()->postDate('< 2020-03-01')->after('2020-02-01')->ids() === [$voucherIds[1]]);

    $criteria = Voucher::find()->id($voucherIds)->status(null);
    Craft::configure($criteria, ['after' => '2020-02-01', 'before' => '2020-03-01']);
    check('after and before set as criteria narrow too, as in Twig', $criteria->ids() === [$voucherIds[1]]);

    check('Codes after a date', count($codes()->after('2020-02-01')->ids()) === 2);
    check('Codes before a date', count($codes()->before('2020-03-01')->ids()) === 2);
    check('Codes created after one date and before another are only those in between', $codes()->after('2020-02-01')->before('2020-03-01')->ids() === [$codeIds[1]]);
    check('A code range with nothing in it returns nothing', $codes()->after('2020-01-01')->before('2020-01-02')->ids() === []);
} finally {
    $transaction->rollBack();
}
