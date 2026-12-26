<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
// Read-only: the codes are built in memory and nothing is saved.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
if (!$craftPath) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT for a development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\conditions\Voucher as VoucherConditionRule;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

// Field layout element conditions call matchElement() on the code being edited, so the rule must compare the
// code's voucher, the same as the query it builds. IDs are arbitrary, because matching doesn't load elements.
$voucherId = 900001;
$otherVoucherId = 900002;
$codeId = 900003;

$conditionFor = static function(int $elementId) {
    $condition = Code::createCondition();
    // Craft before 5.6 only takes one element
    $value = method_exists(VoucherConditionRule::class, 'getElementIds') ? ['elementIds' => [$elementId]] : ['elementId' => $elementId];
    $rule = $condition->createConditionRule(['class' => VoucherConditionRule::class] + $value);
    $condition->addConditionRule($rule);

    return $condition;
};

$code = new Code([
    'id' => $codeId,
    'voucherId' => $voucherId,
]);

check('A code matches the rule for its voucher', $conditionFor($voucherId)->matchElement($code));
check('A code does not match the rule for another voucher', !$conditionFor($otherVoucherId)->matchElement($code));
check('A code does not match a rule set to its own ID', !$conditionFor($codeId)->matchElement($code));
check('A code without a voucher does not match the rule', !$conditionFor($voucherId)->matchElement(new Code(['id' => $codeId])));
