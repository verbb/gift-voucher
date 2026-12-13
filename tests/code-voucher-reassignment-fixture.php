<?php
// Run against a development Craft application with Commerce and Gift Voucher installed, and at least two vouchers.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\db\Query;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\Voucher;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

function storedCode(int $id): array
{
    return (new Query())
        ->select(['voucherId', 'orderId', 'lineItemId', 'codeKey'])
        ->from('{{%giftvoucher_codes}}')
        ->where(['id' => $id])
        ->one();
}

$voucher = Voucher::find()->id($voucherId)->status(null)->one();
$otherVoucher = Voucher::find()->id(['not', $voucherId])->status(null)->one();
if (!$voucher || !$otherVoucher) {
    throw new RuntimeException('The development site needs the configured voucher and at least one other voucher.');
}

// Keep the fixture code inside one rollback.
$transaction = Craft::$app->getDb()->beginTransaction();
try {
    $codeKey = 'REASSIGN-' . strtoupper(bin2hex(random_bytes(6)));
    $code = new Code([
        'voucherId' => $voucher->id,
        'codeKey' => $codeKey,
        'originalAmount' => 50,
        'currentAmount' => 50,
        'enabled' => true,
    ]);
    check('The fixture code saves', Craft::$app->getElements()->saveElement($code));

    $code = Craft::$app->getElements()->getElementById($code->id, Code::class);
    check('The loaded code is linked to the first voucher', $code->getVoucher()?->id === $voucher->id);

    // Mirror the control panel form, which posts the voucher and amounts for an existing code.
    $code->voucherId = $otherVoucher->id;
    $code->orderId = 999999999;
    $code->lineItemId = 999999999;
    $code->codeKey = 'CHANGED-' . $codeKey;
    check('The reassigned code saves', Craft::$app->getElements()->saveElement($code));

    $stored = storedCode($code->id);
    check('The new voucher is stored', (int)$stored['voucherId'] === $otherVoucher->id);
    check('The order link is unchanged', $stored['orderId'] === null);
    check('The line item link is unchanged', $stored['lineItemId'] === null);
    check('The code key is unchanged', $stored['codeKey'] === $codeKey);
    check('The saved code returns the new voucher', $code->getVoucher()?->id === $otherVoucher->id);

    $reloaded = Craft::$app->getElements()->getElementById($code->id, Code::class);
    check('The reloaded code is linked to the new voucher', $reloaded->getVoucher()?->id === $otherVoucher->id);
} finally {
    $transaction->rollBack();
}
