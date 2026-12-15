<?php
// Run against a development Craft application with Commerce and Gift Voucher installed, on MySQL or PostgreSQL.
// Codes are created inside a transaction and rolled back.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');

if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\helpers\CodeHelper;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }

    echo $name . ": PASS\n";
}

function code(string $key, bool $enabled = true): Code
{
    $code = new Code([
        'voucherId' => (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID'),
        'codeKey' => $key,
        'originalAmount' => 20,
        'currentAmount' => 20,
        'enabled' => $enabled,
    ]);

    if (!Craft::$app->getElements()->saveElement($code)) {
        throw new RuntimeException(json_encode($code->getErrors()));
    }

    return $code;
}

$db = Craft::$app->getDb();
$codes = GiftVoucher::$plugin->getCodes();
$suffix = strtoupper(bin2hex(random_bytes(4)));
echo 'Database: ', $db->getDriverName(), "\n";

$transaction = $db->beginTransaction();

try {
    $code = code('CASEKEY' . $suffix);
    $lower = strtolower($code->codeKey);

    $error = '';
    check('The exact key matches', $codes->matchCode($code->codeKey, $error) && $error === '');

    $error = '';
    check('The key in lower case matches', $codes->matchCode($lower, $error) && $error === '');
    check('The code storage finds the code from the lower case key', CodeHelper::getCode($lower)?->id === $code->id);
    check('Storage keeps the code\'s own key', CodeHelper::getCode($lower)?->codeKey === $code->codeKey);
    check('A key that differs only by case isn\'t available for a new code', !$codes->isCodeKeyUnique($lower));
    check('An unused key is available', $codes->isCodeKeyUnique('UNUSED' . $suffix));

    $error = '';
    check('An unknown key is still refused', !$codes->matchCode('NOPE' . $suffix, $error) && $error !== '');

    if ($db->getIsPgsql()) {
        check('The codeKey query param still matches exactly on PostgreSQL', !Code::find()->codeKey($lower)->exists());

        // Two codes can differ only by case on PostgreSQL. Each exact key still finds its own code, but a key that
        // matches both in a different case finds neither.
        $upper = code('DUPKEY' . $suffix);
        $mixed = code('dupkey' . $suffix);
        check('Each exact key finds its own code', CodeHelper::getCode($upper->codeKey)?->id === $upper->id && CodeHelper::getCode($mixed->codeKey)?->id === $mixed->id);

        $error = '';
        check('A key that matches two codes in another case is refused', !$codes->matchCode('DupKey' . $suffix, $error) && $error !== '' && CodeHelper::getCode('DupKey' . $suffix) === null);

        // A disabled code's exact key doesn't resolve to an enabled code that differs only by case.
        $disabled = code('OFFKEY' . $suffix, false);
        $enabled = code('offkey' . $suffix);
        check('A disabled code\'s exact key isn\'t matched to its case twin', CodeHelper::getCode($disabled->codeKey) === null && CodeHelper::getCode($enabled->codeKey)?->id === $enabled->id);
        check('A key that matches an enabled and a disabled code in another case is refused', CodeHelper::getCode('OffKey' . $suffix) === null);

        $alone = code('SOLOOFF' . $suffix, false);
        check('A disabled code isn\'t matched in another case', CodeHelper::getCode(strtolower($alone->codeKey)) === null);
    } else {
        check('MySQL already matched codes in any case, through the column collation', Code::find()->codeKey($lower)->one()?->id === $code->id);
    }
} finally {
    $transaction->rollBack();
}
