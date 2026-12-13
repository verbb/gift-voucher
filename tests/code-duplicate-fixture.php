<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');

if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\elements\User;
use verbb\giftvoucher\elements\Code;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }

    echo $name . ": PASS\n";
}

$elements = Craft::$app->getElements();

// Craft's Duplicate action only runs for elements that pass this check.
$users = array_filter([
    'an admin' => User::find()->admin()->status(null)->one(),
    'a user who can manage codes' => User::find()->admin(false)->can('giftVoucher-manageCodes')->status(null)->one(),
]);

check('The site has an admin', isset($users['an admin']));

// Everything rolls back at the end.
$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $code = new Code([
        'voucherId' => $voucherId,
        'codeKey' => 'DUPLICATE-' . bin2hex(random_bytes(8)),
        'originalAmount' => 50,
        'currentAmount' => 30,
        'enabled' => true,
    ]);

    if (!$elements->saveElement($code)) {
        throw new RuntimeException(json_encode($code->getErrors()));
    }

    foreach ($users as $label => $user) {
        check("Duplicate isn't available for codes to $label", !$elements->canDuplicate($code, $user));
    }

    check('Codes can still be saved and deleted by an admin', $elements->canSave($code, $users['an admin']) && $elements->canDelete($code, $users['an admin']));
} finally {
    $transaction->rollBack();
}
