<?php
// Run only against a disposable Craft 5 development application with Commerce and Gift Voucher installed.
// It creates (and drops) a Craft 4 style `content` table, so it refuses to run when one already exists.
// The Code field layout needs at least one Plain Text field.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a disposable development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\db\Query;
use craft\fields\PlainText;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\migrations\m231229_000000_content_refactor;
use verbb\giftvoucher\migrations\m261209_000000_code_content_refactor;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

$db = Craft::$app->getDb();
$table = '{{%content}}';
if ($db->tableExists($table)) {
    throw new RuntimeException('A legacy content table already exists. Run this only on a disposable site without one.');
}

$field = null;
foreach (Craft::$app->getFields()->getLayoutByType(Code::class)->getCustomFields() as $candidate) {
    if ($candidate instanceof PlainText) {
        $field = $candidate;
        break;
    }
}
if (!$field) {
    throw new RuntimeException('Add a Plain Text field to the Code field layout.');
}
$column = 'field_' . $field->handle . ($field->columnSuffix ? '_' . $field->columnSuffix : '');
$siteId = Craft::$app->getSites()->getPrimarySite()->id;

$newCode = static function(?string $value) use ($voucherId, $field): Code {
    $code = new Code([
        'voucherId' => $voucherId,
        'codeKey' => 'CONTENT-REFACTOR-' . bin2hex(random_bytes(6)),
        'originalAmount' => 10,
        'currentAmount' => 10,
    ]);
    if ($value !== null) {
        $code->setFieldValue($field->handle, $value);
    }
    if (!Craft::$app->getElements()->saveElement($code, false)) {
        throw new RuntimeException('Unable to save fixture code.');
    }

    return $code;
};
$value = static function(Code $code) use ($field): mixed {
    Craft::$app->getElements()->invalidateCachesForElementType(Code::class);

    return Code::find()->id($code->id)->status(null)->one()?->getFieldValue($field->handle);
};
// Craft 4 stored code values in the shared content table, keyed by element and site.
// Pass a different column name to simulate a field renamed or removed since the upgrade.
$legacyRows = static function(array $rows, ?string $legacyColumn = null) use ($db, $table, $column, $siteId): void {
    $legacyColumn ??= $column;
    if (!$db->tableExists($table)) {
        $db->createCommand()->createTable($table, [
            'id' => 'pk',
            'elementId' => 'integer NOT NULL',
            'siteId' => 'integer NOT NULL',
            'title' => 'string',
            $legacyColumn => 'text',
        ])->execute();
        $db->getSchema()->refreshTableSchema($table);
    }
    foreach ($rows as $elementId => $legacyValue) {
        $db->createCommand()->insert($table, ['elementId' => $elementId, 'siteId' => $siteId, $legacyColumn => $legacyValue])->execute();
    }
};
$hasLegacyRow = static fn(Code $code): bool => (new Query())->from($table)->where(['elementId' => $code->id])->exists();
$run = static function(object $migration): void {
    ob_start();
    $result = $migration->up();
    ob_end_clean();
    if ($result === false) {
        throw new RuntimeException('Migration failed: ' . get_class($migration));
    }
};

$codes = [];
try {
    // A Craft 4 install upgrading now: the content refactor must move code values too.
    $codes[] = $upgrading = $newCode(null);
    $legacyRows([$upgrading->id => 'Legacy value, upgrading now']);
    $run(new m231229_000000_content_refactor());
    check('Upgrade moves code content', $value($upgrading) === 'Legacy value, upgrading now');
    check('Upgrade drops the emptied legacy table', !$db->tableExists($table));

    // An install that upgraded before the fix: one stranded code, one code edited since the upgrade.
    $codes[] = $stranded = $newCode(null);
    $codes[] = $edited = $newCode('Edited after upgrade');
    $legacyRows([$stranded->id => 'Stranded legacy value', $edited->id => 'Old legacy value']);
    $run(new m261209_000000_code_content_refactor());
    check('Recovery restores stranded code content', $value($stranded) === 'Stranded legacy value');
    check('Recovery keeps content saved since the upgrade', $value($edited) === 'Edited after upgrade');
    check('Recovery keeps the legacy rows', $hasLegacyRow($stranded) && $hasLegacyRow($edited));

    // Running it again, once the legacy column is gone, or once the legacy table is gone, changes nothing.
    $run(new m261209_000000_code_content_refactor());
    check('Rerun keeps content saved since the upgrade', $value($edited) === 'Edited after upgrade');
    $db->createCommand()->dropTable($table)->execute();
    $codes[] = $unmapped = $newCode(null);
    $legacyRows([$unmapped->id => 'Value of a renamed field'], 'field_renamedSinceUpgrade');
    $run(new m261209_000000_code_content_refactor());
    check('Recovery skips columns that no longer match a field', $value($unmapped) === null && $hasLegacyRow($unmapped));
    $db->createCommand()->dropTable($table)->execute();
    $run(new m261209_000000_code_content_refactor());
    check('Recovery is a no-op without the legacy table', $value($stranded) === 'Stranded legacy value');
} finally {
    foreach ($codes as $code) {
        Craft::$app->getElements()->deleteElement($code, true);
    }
    if ($db->tableExists($table)) {
        $db->createCommand()->dropTable($table)->execute();
    }
}
