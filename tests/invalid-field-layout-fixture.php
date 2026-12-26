<?php
// Run against a development Craft application with Commerce and Gift Voucher installed, on any supported version of
// Craft. Craft 5.8 changed how it checks layouts, so run it on 5.2 to 5.7 as well as the latest version.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');

if (!$craftPath) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\web\Request;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\models\VoucherType;
use verbb\giftvoucher\models\VoucherTypeSite;
use verbb\giftvoucher\services\Codes;
use verbb\giftvoucher\services\VoucherTypes;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }

    echo $name . ": PASS\n";
}

$fields = Craft::$app->getFields();
$projectConfig = Craft::$app->getProjectConfig();
$voucherTypes = GiftVoucher::$plugin->getVoucherTypes();
$codes = GiftVoucher::$plugin->getCodes();
$suffix = bin2hex(random_bytes(4));
echo 'Craft: ', Craft::$app->getVersion(), "\n";

$newField = static function(string $handle) use ($fields): PlainText {
    $field = new PlainText(['name' => $handle, 'handle' => $handle]);

    if (!$fields->saveField($field)) {
        throw new RuntimeException(json_encode($field->getErrors()));
    }

    return $field;
};

// A layout's config as the designer posts it, with the handle each field is given in the layout.
$tabUid = StringHelper::UUID();
$elementUids = [StringHelper::UUID(), StringHelper::UUID()];
$layoutConfig = static function(string $tabName, array $handles, array $layoutFields) use ($tabUid, $elementUids): array {
    $elements = [];

    foreach ($layoutFields as $i => $field) {
        // The designer posts the handle before the field. Craft before 5.4.5 ignores a handle that comes after it.
        $elements[] = ['type' => CustomField::class, 'uid' => $elementUids[$i], 'handle' => $handles[$i], 'fieldUid' => $field->uid];
    }

    return ['tabs' => [['name' => $tabName, 'uid' => $tabUid, 'elements' => $elements]]];
};

// Builds the voucher type from a form, as the control panel does. It never loads the stored layout.
$postedType = static function(?VoucherType $existing, string $name, string $handle, array $config) use ($fields): VoucherType {
    $voucherType = new VoucherType(['id' => $existing?->id, 'name' => $name, 'handle' => $handle]);
    $voucherType->setSiteSettings(array_map(
        static fn(int $siteId): VoucherTypeSite => new VoucherTypeSite(['siteId' => $siteId, 'hasUrls' => false]),
        array_combine(Craft::$app->getSites()->getAllSiteIds(), Craft::$app->getSites()->getAllSiteIds()),
    ));
    $layoutId = $existing ? GiftVoucher::$plugin->getVoucherTypes()->getVoucherTypeById($existing->id)->fieldLayoutId : null;
    $layoutUid = $layoutId ? $fields->getLayoutById($layoutId)->uid : null;
    $voucherType->setFieldLayout($fields->createLayout(['uid' => $layoutUid, 'id' => $layoutId, 'type' => Voucher::class] + $config));

    return $voucherType;
};

// The errors the layout designer shows. Craft 5.8 changed which ones it uses.
$shownErrors = static fn(FieldLayout $layout): array => version_compare(Craft::$app->getVersion(), '5.8.0', '>=')
    ? $layout->getErrors('customFields')
    : $layout->getErrorSummary(true);
$namesHandle = static fn(FieldLayout $layout, string $handle): bool => str_contains(implode(' ', $shownErrors($layout)), "\"$handle\"");

// The tab name and handles in a stored layout.
$summary = static function(?FieldLayout $layout): array {
    $tab = $layout?->getTabs()[0] ?? null;

    return $tab ? [$tab->name, array_map(static fn($field): string => $field->handle, $layout->getCustomFields())] : [];
};
$typeLayout = static fn(int $id): array => $summary($fields->getLayoutById((int)$voucherTypes->getVoucherTypeById($id)->fieldLayoutId));
$typeConfig = static fn(): array => $projectConfig->get(VoucherTypes::CONFIG_VOUCHERTYPES_KEY) ?? [];

// This script never runs the request that flushes project config, so its changes only exist in memory.
// The transaction rolls back the records the project config handlers write.
$request = Craft::$app->getRequest();
$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $one = $newField('layoutOne' . $suffix);
    $two = $newField('layoutTwo' . $suffix);
    $layoutFields = [$one, $two];
    $handle = 'gvLayoutFixture' . $suffix;

    // A new voucher type
    $before = $typeConfig();
    $voucherType = $postedType(null, 'Layout fixture', $handle, $layoutConfig('Content', ['same', 'same'], $layoutFields));
    check('A new voucher type with two matching handles is refused', !$voucherTypes->saveVoucherType($voucherType));
    check('The layout has an error that names the handle', $voucherType->hasErrors() && $namesHandle($voucherType->getVoucherFieldLayout(), 'same'));
    check('Nothing reaches project config', $typeConfig() === $before && !$voucherType->id);

    $voucherType = $postedType(null, 'Layout fixture', $handle, $layoutConfig('Content', ['first', 'second'], $layoutFields));
    check('A valid layout saves', $voucherTypes->saveVoucherType($voucherType) && $typeLayout($voucherType->id) === ['Content', ['first', 'second']]);

    // An existing voucher type
    $before = $typeConfig();
    $clash = $postedType($voucherType, 'Renamed', $handle, $layoutConfig('Changed', ['first', 'first'], $layoutFields));
    check('Matching handles are refused on an existing voucher type', !$voucherTypes->saveVoucherType($clash) && $clash->getVoucherFieldLayout()->hasErrors());
    check('The refused layout is kept to correct', $summary($clash->getVoucherFieldLayout()) === ['Changed', ['first', 'first']]);
    check('Project config and the stored layout stay the same', $typeConfig() === $before && $typeLayout($voucherType->id) === ['Content', ['first', 'second']]);

    // Renaming a field can make a stored layout invalid. The first field keeps its own handle in this layout.
    $config = $layoutConfig('Content', [null, 'renamed' . $suffix], $layoutFields);
    check('A layout with one renamed handle saves', $voucherTypes->saveVoucherType($postedType($voucherType, 'Layout fixture', $handle, $config)));
    $one->handle = 'renamed' . $suffix;
    check('The field can be renamed to match', $fields->saveField($one));

    // Saving a layout makes Craft load them again, as it would in the next request.
    $fields->saveLayout($fields->getLayoutById($voucherTypes->getVoucherTypeById($voucherType->id)->fieldLayoutId), false);
    $matching = ['renamed' . $suffix, 'renamed' . $suffix];
    check('The stored layout is now invalid', $typeLayout($voucherType->id) === ['Content', $matching]);

    // Nothing else on the page saves until the handle is corrected, and the error says which one it is.
    $before = $typeConfig();
    $edited = $postedType($voucherType, 'New name', $handle, $config);
    check('Other settings are refused until the handle is corrected', !$voucherTypes->saveVoucherType($edited) && $typeConfig() === $before);
    check('The error names the renamed handle', $namesHandle($edited->getVoucherFieldLayout(), 'renamed' . $suffix));
    check('The stored layout is kept', $typeLayout($voucherType->id) === ['Content', $matching]);

    $fixed = $postedType($voucherType, 'New name', $handle, $layoutConfig('Fixed', ['first', 'second'], $layoutFields));
    check('Correcting the handle saves the other settings too', $voucherTypes->saveVoucherType($fixed) && $voucherTypes->getVoucherTypeById($voucherType->id)->name === 'New name');
    check('The corrected layout is stored', $typeLayout($voucherType->id) === ['Fixed', ['first', 'second']]);

    // Project config from another environment, for an existing voucher type and a new one
    $uid = $voucherTypes->getVoucherTypeById($voucherType->id)->uid;
    $deployed = $typeConfig()[$uid];
    $layoutUid = array_key_first($deployed['voucherFieldLayouts']);
    $deployed['voucherFieldLayouts'] = [$layoutUid => $layoutConfig('Deployed', ['same', 'same'], $layoutFields)];
    $projectConfig->set(VoucherTypes::CONFIG_VOUCHERTYPES_KEY . '.' . $uid, $deployed);
    check('A deployed layout replaces the stored one', $typeLayout($voucherType->id) === ['Deployed', ['same', 'same']]);

    $newUid = StringHelper::UUID();
    $deployed['handle'] .= 'New';
    $deployed['voucherFieldLayouts'] = [StringHelper::UUID() => $layoutConfig('Deployed', ['same', 'same'], $layoutFields)];
    $projectConfig->set(VoucherTypes::CONFIG_VOUCHERTYPES_KEY . '.' . $newUid, $deployed);
    $newType = $voucherTypes->getVoucherTypeByUid($newUid);
    check('A deployed voucher type gets its layout', $newType->fieldLayoutId && $typeLayout($newType->id) === ['Deployed', ['same', 'same']]);

    // The code layout, posted from the settings page
    $codeLayout = static fn(): array => $summary($fields->getLayoutByType(Code::class));
    $post = static function(array $config) use ($fields): void {
        $layout = $fields->getLayoutByType(Code::class);
        $request = (new ReflectionClass(Request::class))->newInstanceWithoutConstructor();
        $request->setIsCpRequest(true);
        $request->setBodyParams(['settings' => ['fieldLayout' => json_encode(['uid' => $layout->uid, 'id' => $layout->id, 'type' => Code::class] + $config)]]);
        Craft::$app->set('request', $request);
    };

    $post($layoutConfig('Codes', ['first', 'second'], $layoutFields));
    check('A valid code layout is allowed', GiftVoucher::$plugin->beforeSaveSettings() && $codes->getInvalidFieldLayout() === null);
    $codes->saveFieldLayout();
    check('The code layout is stored', $codeLayout() === ['Codes', ['first', 'second']]);

    $post($layoutConfig('Changed', ['same', 'same'], $layoutFields));
    check('Matching handles stop the settings saving', !GiftVoucher::$plugin->beforeSaveSettings());
    check('The settings page gets the refused layout and its error', $summary($codes->getInvalidFieldLayout()) === ['Changed', ['same', 'same']] && $namesHandle($codes->getInvalidFieldLayout(), 'same'));

    $codesConfig = $projectConfig->get(Codes::CONFIG_FIELDLAYOUT_KEY);
    $projectConfig->set(Codes::CONFIG_FIELDLAYOUT_KEY, [array_key_first($codesConfig) => $layoutConfig('Deployed', ['same', 'same'], $layoutFields)]);
    check('A deployed code layout replaces the stored one', $codeLayout() === ['Deployed', ['same', 'same']]);

    $post($layoutConfig('Deployed', ['same', 'same'], $layoutFields));
    check('An unchanged code layout that’s invalid is refused, and its error names the handle', !GiftVoucher::$plugin->beforeSaveSettings() && $namesHandle($codes->getInvalidFieldLayout(), 'same'));

    // The Emails settings post no layout.
    $noLayout = (new ReflectionClass(Request::class))->newInstanceWithoutConstructor();
    $noLayout->setIsCpRequest(true);
    $noLayout->setBodyParams(['settings' => ['attachPdfToEmails' => []]]);
    Craft::$app->set('request', $noLayout);
    check('Settings posted without a layout still save', GiftVoucher::$plugin->beforeSaveSettings());

    $post($layoutConfig('Fixed', ['first', 'second'], $layoutFields));
    check('Correcting the code layout is allowed', GiftVoucher::$plugin->beforeSaveSettings());
} finally {
    $transaction->rollBack();
    Craft::$app->set('request', $request);
}
