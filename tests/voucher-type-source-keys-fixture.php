<?php
// Run against a development Craft application with Commerce and Gift Voucher installed and at least one voucher type.
// Nothing is saved. The project config is swapped for one that has no listeners and is never written.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherTypeId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_TYPE_ID');
if (!$craftPath || !$voucherTypeId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_TYPE_ID for a development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\elements\User;
use craft\helpers\ElementHelper;
use craft\helpers\StringHelper;
use craft\services\ElementSources;
use craft\services\ProjectConfig;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\fields\Codes;
use verbb\giftvoucher\fields\Vouchers;
use verbb\giftvoucher\migrations\m261225_000000_voucher_type_source_keys;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

$voucherType = GiftVoucher::$plugin->getVoucherTypes()->getVoucherTypeById($voucherTypeId);
$admin = User::find()->admin()->status(null)->one();
if (!$voucherType || !$admin) {
    throw new RuntimeException('The voucher type or an admin was not found.');
}
// The Vouchers index only lists the voucher types that the signed-in user can manage.
Craft::$app->getUser()->setIdentity($admin);

$projectConfig = new class extends ProjectConfig {
    public string $incomingSchemaVersion = '3.1.1';

    public function get(?string $path = null, bool $getFromExternalConfig = false): mixed
    {
        return $path === 'plugins.gift-voucher.schemaVersion' ? $this->incomingSchemaVersion : parent::get($path, $getFromExternalConfig);
    }
};
$projectConfig->writeYamlAutomatically = false;
Craft::$app->set('projectConfig', $projectConfig);
$projectConfig->readOnly = false;

$oldKey = 'voucherType:' . $voucherType->id;
$newKey = 'voucherType:' . $voucherType->uid;
$deletedKey = 'voucherType:999999999';
$sources = [
    ['type' => 'native', 'key' => '*', 'tableAttributes' => ['price'], 'disabled' => false],
    ['type' => 'heading', 'heading' => 'Fixture'],
    ['type' => 'native', 'key' => $oldKey, 'tableAttributes' => ['sku'], 'disabled' => true],
    ['type' => 'native', 'key' => $deletedKey, 'disabled' => false],
    ['type' => 'custom', 'key' => 'custom:fixture', 'label' => 'Fixture'],
];
$sourcePath = static fn(string $elementType): string => ProjectConfig::PATH_ELEMENT_SOURCES . '.' . $elementType;
$fields = [];
foreach (['vouchers' => [Vouchers::class, [$oldKey, $deletedKey]], 'codes' => [Codes::class, [$oldKey]], 'all' => [Vouchers::class, '*'], 'other' => ['craft\fields\Entries', [$oldKey]]] as $name => [$type, $value]) {
    $fields[$name] = ProjectConfig::PATH_FIELDS . '.' . StringHelper::UUID();
    $projectConfig->set($fields[$name], ['name' => 'Fixture', 'handle' => 'fixture' . $name, 'type' => $type, 'settings' => ['sources' => $value]]);
}
foreach ([Voucher::class, Code::class] as $elementType) {
    $projectConfig->set($sourcePath($elementType), $sources);
}
$fieldSources = static fn(string $name): mixed => $projectConfig->get($fields[$name] . '.settings.sources');
$migrate = static fn(): bool => (new m261225_000000_voucher_type_source_keys())->safeUp();

// Project config files that already have the new version carry the right keys, whatever this environment's IDs are.
$projectConfig->incomingSchemaVersion = '3.1.2';
$migrate();
check('Nothing changes when the incoming config is already updated', $fieldSources('vouchers') === [$oldKey, $deletedKey]);

$projectConfig->incomingSchemaVersion = '3.1.1';
$projectConfig->readOnly = true;
$migrate();
check('Nothing changes, and nothing fails, when project config is read-only', $fieldSources('vouchers') === [$oldKey, $deletedKey]);

$projectConfig->readOnly = false;
// Running it again must not change anything.
$migrate();
$migrate();
check('A Gift Vouchers field keeps its voucher type', $fieldSources('vouchers') === [$newKey, $deletedKey]);
check('A Gift Voucher Codes field keeps its voucher type', $fieldSources('codes') === [$newKey]);
check('A field with every source is unchanged', $fieldSources('all') === '*');
check('Other field types are unchanged', $fieldSources('other') === [$oldKey]);

foreach ([Voucher::class, Code::class] as $elementType) {
    $name = $elementType::displayName();
    $saved = $projectConfig->get($sourcePath($elementType));
    check("{$name}: customised sources keep their order and other settings", array_column($saved, 'key') === ['*', $newKey, $deletedKey, 'custom:fixture'] && $saved[2]['tableAttributes'] === ['sku'] && $saved[2]['disabled'] === true);

    $elementSources = Craft::$app->getElementSources();
    $visible = array_column($elementSources->getSources($elementType, ElementSources::CONTEXT_INDEX), 'key');
    $all = array_column($elementSources->getSources($elementType, ElementSources::CONTEXT_INDEX, true), 'key');
    check("{$name}: a hidden voucher type stays hidden", !in_array($newKey, $visible, true) && in_array($newKey, $all, true));

    $projectConfig->remove($sourcePath($elementType));
    // Forget the customised sources.
    Craft::$app->set('elementSources', ElementSources::class);
    $source = ElementHelper::findSource($elementType, $newKey);
    check("{$name}: the source has the voucher type’s criteria and its old key", $source['criteria']['typeId'] === $voucherType->id && $source['data']['legacy-key'] === $oldKey);
    check("{$name}: an old key still finds the source", (ElementHelper::findSource($elementType, $oldKey)['key'] ?? null) === $newKey);
    check("{$name}: a deleted voucher type’s old key finds nothing", ElementHelper::findSource($elementType, $deletedKey) === null);
}

foreach ([Vouchers::class, Codes::class] as $fieldType) {
    $field = new $fieldType(['sources' => [$oldKey, $deletedKey]]);
    (new ReflectionMethod($field, 'settingsTemplateVariables'))->invoke($field);
    check($fieldType::displayName() . ': the settings page selects the voucher type an old key means', $field->sources === [$newKey, $deletedKey]);
}

echo "Voucher type source keys fixture complete.\n";
