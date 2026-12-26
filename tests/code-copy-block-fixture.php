<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// Checks that a code with a Matrix block can be saved as a new code, which posts a blank ID to the save action. Adds its own Matrix
// field and voucher type, and uses its own field layout for codes.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');

if (!$craftPath) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT for a development site.');
}

// Boot the web application, so the edit page's own action runs with its permissions and response.
$_SERVER = array_merge($_SERVER, ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/gift-voucher/codes', 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => $craftPath . '/web/index.php', 'HTTP_HOST' => 'localhost', 'SERVER_NAME' => 'localhost', 'SERVER_PORT' => '80', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'fixture']);
ob_start();
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

use craft\commerce\Plugin as Commerce;
use craft\db\Query;
use craft\elements\Entry;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\TitleField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\web\Request;
use craft\web\Response;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\models\VoucherType;
use verbb\giftvoucher\models\VoucherTypeSite;
use verbb\giftvoucher\services\Codes;

$failures = 0;

function check(string $name, bool $condition): void
{
    global $failures;
    $failures += $condition ? 0 : 1;
    fwrite(STDOUT, $name . ': ' . ($condition ? 'PASS' : 'FAIL') . "\n");
}

function saved(bool $success, object $model): void
{
    if (!$success) {
        throw new RuntimeException($model::class . ' ' . json_encode($model->getErrors()));
    }
}

$plugin = GiftVoucher::$plugin;
// Plugins choose their console controllers when PHP runs from the command line.
$plugin->controllerNamespace = 'verbb\\giftvoucher\\controllers';
$elements = $app->getElements();
$fields = $app->getFields();
$projectConfig = $app->getProjectConfig();
$suffix = bin2hex(random_bytes(4));
$text = 'text' . $suffix;
$blocks = 'blocks' . $suffix;

$admin = User::find()->admin()->status(null)->one() ?? throw new RuntimeException('An admin was not found.');
$app->getUser()->setIdentity($admin);
$primarySite = $app->getSites()->getPrimarySite();

// This script never runs the request that writes project config, so the fields, types and code layout only exist in memory.
// The transaction rolls back the records the project config handlers write. It's also rolled back if the script stops early.
$projectConfig->writeYamlAutomatically = false;
$transaction = $app->getDb()->beginTransaction();

try {
    $newLayout = static function(string $type, array $layoutElements): FieldLayout {
        $layout = new FieldLayout(['type' => $type]);
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
        $tab->setElements($layoutElements);
        $layout->setTabs([$tab]);

        return $layout;
    };
    $textField = new PlainText(['name' => 'Text', 'handle' => $text]);
    saved($fields->saveField($textField), $textField);
    $entryType = new EntryType(['name' => 'Block', 'handle' => 'block' . $suffix, 'hasTitleField' => true]);
    $entryType->setFieldLayout($newLayout(Entry::class, [new EntryTitleField(), new CustomField($textField)]));
    saved($app->getEntries()->saveEntryType($entryType), $entryType);
    $matrix = Craft::createObject(['class' => Matrix::class, 'name' => 'Blocks', 'handle' => $blocks, 'entryTypes' => [$entryType], 'viewMode' => 'blocks']);
    saved($fields->saveField($matrix), $matrix);
    $projectConfig->set(Codes::CONFIG_FIELDLAYOUT_KEY, [StringHelper::UUID() => $newLayout(Code::class, [new CustomField($textField), new CustomField($matrix)])->getConfig()]);

    $voucherType = new VoucherType(['name' => 'Fixture', 'handle' => 'gvCopy' . $suffix]);
    // A voucher type needs settings for every site
    $siteIds = $app->getSites()->getAllSiteIds();
    $voucherType->setSiteSettings(array_combine($siteIds, array_map(static fn(int $id) => new VoucherTypeSite(['siteId' => $id, 'hasUrls' => false]), $siteIds)));
    $voucherType->setFieldLayout($newLayout(Voucher::class, [new TitleField()]));
    saved($plugin->getVoucherTypes()->saveVoucherType($voucherType), $voucherType);
    $store = Commerce::getInstance()->getStores()->getStoreBySiteId($primarySite->id);
    $voucher = new Voucher(['typeId' => $voucherType->id, 'siteId' => $primarySite->id, 'title' => 'Fixture', 'sku' => 'COPY-' . $suffix, 'price' => 50.0, 'customAmount' => 0.0, 'enabled' => true, 'taxCategoryId' => Commerce::getInstance()->getTaxCategories()->getDefaultTaxCategory()->id, 'shippingCategoryId' => Commerce::getInstance()->getShippingCategories()->getDefaultShippingCategory($store->id)->id]);
    saved($elements->saveElement($voucher), $voucher);

    // What the edit page posts for some blocks, given their UIDs
    $posted = static fn(array $texts): array => [
        'sortOrder' => array_keys($texts),
        'entries' => array_combine(
            array_map(static fn(string $uid): string => "uid:$uid", array_keys($texts)),
            array_map(static fn(string $value): array => ['type' => $entryType->handle, 'enabled' => '1', 'title' => $value, 'fields' => [$text => $value]], array_values($texts)),
        ),
    ];
    $load = static fn(int $id): Code => Code::find()->id($id)->status(null)->one() ?? throw new RuntimeException("Code $id wasn’t found.");
    $entries = static fn(int $id): array => $load($id)->getFieldValue($blocks)->status(null)->all();
    // Everything on a code that a copy could change by mistake
    $state = static fn(int $id): array => [
        (new Query())->select(['codeKey', 'voucherId', 'originalAmount', 'currentAmount'])->from('{{%giftvoucher_codes}}')->where(['id' => $id])->one(),
        $load($id)->getFieldValue($text),
        array_map(static fn(Entry $entry): array => [$entry->id, $entry->uid, $entry->title, $entry->getFieldValue($text)], $entries($id)),
    ];
    // Posts to the save action, and returns the saved code's ID.
    $save = static function(array $body) use ($admin, $app, $plugin, $voucher): int {
        $request = new Request(['cookieValidationKey' => 'fixture', 'enableCsrfValidation' => false, 'isConsoleRequest' => false]);
        $request->setIsCpRequest(true);
        $request->getHeaders()->set('X-Http-Method-Override', 'POST');
        $request->setBodyParams($body + ['voucher' => [$voucher->id], 'enabled' => '1', 'originalAmount' => '50', 'currentAmount' => '30', 'redirect' => $app->getSecurity()->hashData('gift-voucher/codes/{id}')]);
        $app->set('request', $request);
        $app->set('response', new Response());
        $app->getUser()->setIdentity($admin);

        try {
            $response = $plugin->runAction('codes/save') ?? throw new RuntimeException('Refused: ' . json_encode($app->getUrlManager()->getRouteParams()['code']->getErrors()));
        } finally {
            $app->controller = null;
        }

        return (int)StringHelper::afterLast(strtok($response->getHeaders()->get('location'), '?'), '/');
    };

    // Craft only offers blocks once a code is saved, so the code comes first.
    $original = $save(['fields' => [$text => 'Original']]);
    check('A new code saves when the request has no ID', $original > 0 && $load($original)->getFieldValue($text) === 'Original');
    check('Blocks can be added to it', $save(['codeId' => $original, 'fields' => [$blocks => $posted([StringHelper::UUID() => 'First', StringHelper::UUID() => 'Second'])]]) === $original && count($entries($original)) === 2);
    $before = $state($original);
    [$first, $second] = $entries($original);

    try {
        $copy = $save(['codeId' => '', 'fields' => [$text => 'Copy', $blocks => $posted([$first->uid => 'First', $second->uid => 'Second'])]]);
    } catch (yii\db\Exception $e) {
        $copy = $original;
        // The database's error, without the query
        fwrite(STDOUT, '  ' . $e::class . ': ' . ($e->errorInfo[2] ?? '') . "\n");
    }

    check('A code with blocks can be saved as a new code', $copy !== $original);
    check('The new code has the blocks', $copy !== $original && array_map(static fn(Entry $entry): array => [$entry->title, $entry->getFieldValue($text), $entry->getPrimaryOwnerId()], $entries($copy)) === [['First', 'First', $copy], ['Second', 'Second', $copy]]);
    check('It has its own key', $load($copy)->codeKey && $load($copy)->codeKey !== $before[0]['codeKey']);
    check('The original hasn’t changed', $state($original) === $before);

    check('A code with blocks still saves', $save(['codeId' => $original, 'fields' => [$blocks => $posted([$second->uid => 'Second changed', $first->uid => 'First'])]]) === $original);
    check('It keeps its own blocks', array_map(static fn(Entry $entry): array => [$entry->id, $entry->title], $entries($original)) === [[$second->id, 'Second changed'], [$first->id, 'First']]);
    $new = $save(['codeId' => '', 'fields' => [$text => 'New']]);
    check('A new code without blocks saves when the ID is blank', !in_array($new, [$original, $copy], true) && $load($new)->getFieldValue($text) === 'New');
} catch (Throwable $e) {
    // Craft's own error page lists the request's cookies and environment, so only show the message.
    $failures++;

    for (; $e; $e = $e->getPrevious()) {
        fwrite(STDOUT, $e::class . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
    }
} finally {
    $app->controller = null;
    $transaction->rollBack();
    ob_end_clean();
}

// The connection only sees the rows from before the test once it's rolled back.
$left = static fn(string $table): bool => (new Query())->from($table)->where(['like', 'handle', $suffix])->exists();
check('Nothing is left behind', !$left('{{%fields}}') && !$left('{{%entrytypes}}') && !$left('{{%giftvoucher_vouchertypes}}'));

exit($failures ? 1 : 0);
