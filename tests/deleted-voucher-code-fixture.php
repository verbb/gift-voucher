<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');

if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\db\Query;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\Voucher;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }

    echo $name . ": PASS\n";
}

$codes = GiftVoucher::$plugin->getCodes();
$elements = Craft::$app->getElements();

// The voucher is soft-deleted, then permanently deleted. Everything rolls back at the end.
$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $voucher = Voucher::find()->id($voucherId)->status(null)->one();
    check('The test voucher exists', $voucher !== null);

    $code = new Code([
        'voucherId' => $voucherId,
        'codeKey' => 'DELETED-VOUCHER-' . bin2hex(random_bytes(8)),
        'originalAmount' => 30,
        'currentAmount' => 30,
        'enabled' => true,
    ]);

    if (!$elements->saveElement($code)) {
        throw new RuntimeException(json_encode($code->getErrors()));
    }

    $error = '';
    check('A code with a live voucher is accepted', $codes->matchCode($code->codeKey, $error) && $error === '');

    check('The voucher soft-deletes', $elements->deleteElement($voucher));

    $error = '';
    check('A code whose voucher is trashed is rejected at add-code', !$codes->matchCode($code->codeKey, $error) && $error !== '');
    check('A code whose voucher is trashed is still found by code queries', Code::find()->id($code->id)->status(null)->exists());

    $trashed = Voucher::find()->id($voucherId)->status(null)->trashed()->one();
    check('The voucher deletes permanently', $trashed && $elements->deleteElement($trashed, true));

    $row = (new Query())->select(['voucherId', 'currentAmount'])->from('{{%giftvoucher_codes}}')->where(['id' => $code->id])->one();
    check('The code keeps its balance with no voucher', $row && $row['voucherId'] === null && (float)$row['currentAmount'] === 30.0);
    check('A code whose voucher is purged is still found by ID', Code::find()->id($code->id)->status(null)->exists());
    check('A code whose voucher is purged is still found by code key', Code::findOne(['codeKey' => $code->codeKey]) !== null);
    $loaded = Code::find()->id($code->id)->status(null)->with(['voucher'])->all();
    check('A code whose voucher is purged still loads when vouchers are loaded with their codes', count($loaded) === 1 && $loaded[0]->getVoucher() === null);
    $allSource = array_values(array_filter(Code::sources('index'), fn($source) => ($source['key'] ?? null) === '*'))[0] ?? null;
    $allQuery = Code::find()->id($code->id)->status(null);
    Craft::configure($allQuery, $allSource['criteria'] ?? []);
    check('A code whose voucher is purged is listed in the control panel\'s All voucher types source', $allSource !== null && $allQuery->exists());
    check('A voucher type filter still excludes codes without a voucher', !Code::find()->id($code->id)->typeId($voucher->typeId)->status(null)->exists());

    $error = '';
    check('A code whose voucher is purged is rejected at add-code', !$codes->matchCode($code->codeKey, $error) && $error !== '');
} finally {
    $transaction->rollBack();
}
