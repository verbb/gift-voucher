<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\Voucher;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

$voucher = Voucher::find()->id($voucherId)->status(null)->one();
if (!$voucher) {
    throw new RuntimeException('GIFT_VOUCHER_TEST_VOUCHER_ID must be an existing voucher.');
}

// Keep the fixture code inside one rollback.
$transaction = Craft::$app->getDb()->beginTransaction();
try {
    $code = new Code([
        'voucherId' => $voucher->id,
        'codeKey' => 'CODE-QUERY-' . bin2hex(random_bytes(8)),
        'originalAmount' => 10,
        'currentAmount' => 10,
        'enabled' => true,
    ]);
    if (!Craft::$app->getElements()->saveElement($code)) {
        throw new RuntimeException(json_encode($code->getErrors()));
    }

    $unknownSku = 'NO-SUCH-SKU-' . bin2hex(random_bytes(8));
    $view = Craft::$app->getView();
    $view->setTemplateMode('site');

    check('There are codes to filter', Code::find()->count() > 0);
    check('A voucher SKU finds its codes', in_array($code->id, Code::find()->voucher($voucher->sku)->ids()));
    check('A voucher finds its codes', in_array($code->id, Code::find()->voucher($voucher)->ids()));
    check('A voucher SKU only finds codes for that voucher', !Code::find()->voucher($voucher->sku)->andWhere(['not', ['giftvoucher_codes.voucherId' => $voucher->id]])->exists());
    check('An unknown voucher SKU finds no codes', Code::find()->voucher($unknownSku)->count() === 0);
    check('An unsaved voucher finds no codes', Code::find()->voucher(new Voucher())->count() === 0);
    check('An empty voucher ID list finds no codes', Code::find()->voucherId([])->count() === 0);
    check('An empty order ID list finds no codes', Code::find()->orderId([])->count() === 0);
    check('An empty line item ID list finds no codes', Code::find()->lineItemId([])->count() === 0);
    check('A null order ID and line item ID leave the query unfiltered', Code::find()->orderId(null)->lineItemId(null)->count() === Code::find()->count());
    check('An empty order ID list finds no codes in Twig', $view->renderString('{{ craft.giftVoucher.codes().orderId([]).count() }}') === '0');
    check('An unknown voucher SKU finds no codes in Twig', $view->renderString('{{ craft.giftVoucher.codes().voucher(sku).count() }}', ['sku' => $unknownSku]) === '0');
    check('An unknown voucher SKU param finds no codes in Twig', $view->renderString('{{ craft.giftVoucher.codes({ voucher: sku }).count() }}', ['sku' => $unknownSku]) === '0');
    check('A null voucher leaves the query unfiltered', Code::find()->voucher(null)->count() === Code::find()->count());
} finally {
    $transaction->rollBack();
}
