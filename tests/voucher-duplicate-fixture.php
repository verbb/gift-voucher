<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// New vouchers use the configured voucher's type, whose field layout must have no required fields. Use a type with more
// than one site to cover copies on several sites.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');

if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}

// Boot the web application, so the edit page's own action runs with its permissions and response.
$_SERVER = array_merge($_SERVER, ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/gift-voucher/vouchers', 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => $craftPath . '/web/index.php', 'HTTP_HOST' => 'localhost', 'SERVER_NAME' => 'localhost', 'SERVER_PORT' => '80', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'fixture']);
ob_start();
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

use craft\base\Element;
use craft\commerce\helpers\Purchasable as PurchasableHelper;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use craft\web\Request;
use craft\web\Response;
use craft\web\View;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Voucher;

$failures = 0;

function check(string $name, bool $condition): void
{
    global $failures;
    $failures += $condition ? 0 : 1;
    fwrite(STDOUT, $name . ': ' . ($condition ? 'PASS' : 'FAIL') . "\n");
}

$plugin = GiftVoucher::$plugin;
$elements = $app->getElements();

// Plugins choose their console controllers when PHP runs from the command line.
$plugin->controllerNamespace = 'verbb\\giftvoucher\\controllers';

$template = Voucher::find()->id($voucherId)->status(null)->one();
$admin = User::find()->admin()->status(null)->one();

if (!$template || !$admin) {
    throw new RuntimeException('The voucher or an admin was not found.');
}

$load = static fn(int $id, ?int $siteId = null): ?Voucher => Voucher::find()->id($id)->siteId($siteId ?? $template->siteId)->status(null)->one();
$pluginSku = static fn(int $id): string => (string)(new Query())->select('sku')->from('{{%giftvoucher_vouchers}}')->where(['id' => $id])->scalar();
$commerceSku = static fn(int $id): string => (string)(new Query())->select('sku')->from('{{%commerce_purchasables}}')->where(['id' => $id])->scalar();
$canBeBought = static fn(Voucher $voucher): bool => $voucher->getIsAvailable();
$hasTemporarySku = static fn(int $id): bool => PurchasableHelper::isTempSku($pluginSku($id)) && $pluginSku($id) === $commerceSku($id);

$newVoucher = static function(string $sku, bool $enabled = true) use ($elements, $load, $template): Voucher {
    $voucher = new Voucher([
        'typeId' => $template->typeId,
        'siteId' => $template->siteId,
        'title' => $sku,
        'slug' => strtolower($sku),
        'sku' => $sku,
        'price' => 50,
        'enabled' => $enabled,
        'postDate' => new DateTime('-1 day'),
        'taxCategoryId' => $template->taxCategoryId,
        'shippingCategoryId' => $template->shippingCategoryId,
    ]);

    if (!$elements->saveElement($voucher)) {
        throw new RuntimeException(json_encode($voucher->getErrors()));
    }

    return $load($voucher->id);
};
// The same call Craft's Duplicate action makes for each selected voucher.
$duplicate = static fn(int $id, array $attributes = []): int => $elements->duplicateElement($load($id), $attributes + ['isProvisionalDraft' => false, 'draftId' => null])->id;
// Saves a voucher the way the edit page does.
$save = static function(Voucher $voucher) use ($elements): bool {
    $voucher->setScenario($voucher->enabled && $voucher->getEnabledForSite() ? Element::SCENARIO_LIVE : Element::SCENARIO_DEFAULT);

    return $elements->saveElement($voucher);
};
// Posts the edit page's form to one of its actions, and returns the response.
$post = static function(string $action, Voucher $voucher, array $body = []) use ($admin, $app, $plugin): array {
    $request = new Request(['cookieValidationKey' => 'fixture', 'enableCsrfValidation' => false, 'isConsoleRequest' => false]);
    $request->setIsCpRequest(true);
    $request->getHeaders()->set('Accept', 'application/json');
    $request->getHeaders()->set('X-Http-Method-Override', 'POST');
    $request->setBodyParams($body + [
        'voucherId' => $voucher->id,
        'siteId' => $voucher->siteId,
        'title' => $voucher->title,
        'slug' => $voucher->slug,
        'sku' => $voucher->sku,
        'price' => '50',
        'enabled' => '1',
        'enabledForSite' => '1',
        'promotable' => '1',
        'availableForPurchase' => '1',
        'taxCategoryId' => $voucher->taxCategoryId,
        'shippingCategoryId' => $voucher->shippingCategoryId,
    ]);

    $app->set('request', $request);
    $app->set('response', new Response());
    $app->getUser()->setIdentity($admin);
    // Craft caches the user's sites for the length of a request.
    (fn() => $this->_editableSiteIds = null)->call($app->getSites());

    return $plugin->runAction('vouchers/' . $action)->data;
};
// Runs "Save as a new gift voucher", and returns the copy's ID.
$saveAsNew = static function(Voucher $voucher, array $body = []) use ($post): int {
    $data = $post('duplicate', $voucher, $body);

    if (!$data['success']) {
        throw new RuntimeException(json_encode($data['errors']));
    }

    return $data['id'];
};
// The value of the SKU field in the edit page's form
$shownSku = static function(Voucher $voucher) use ($app): string {
    $html = $app->getView()->renderString("{% import 'gift-voucher/vouchers/_fields' as fields %}{{ fields.generalFields(voucher) }}", ['voucher' => $voucher], View::TEMPLATE_MODE_CP);
    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="utf-8"?><form>' . $html . '</form>');

    return (new DOMXPath($document))->evaluate('string(//input[@name="sku"]/@value)');
};

$voucherType = $plugin->getVoucherTypes()->getVoucherTypeById($template->typeId);
$originalSkuFormat = $voucherType->skuFormat;
$prefix = 'FIXTURE-' . strtoupper(bin2hex(random_bytes(4)));
$transaction = $app->getDb()->beginTransaction();

try {
    // Duplicate on the index
    $original = $newVoucher($prefix . '-A');
    $copyId = $duplicate($original->id);
    $copy = $load($copyId);
    check('A copy of a live voucher is disabled', $copy->getStatus() === Voucher::STATUS_DISABLED && !$canBeBought($copy));
    check('A copy has the same temporary SKU as Commerce', $hasTemporarySku($copyId));
    check('A copy’s SKU is shown as blank on the index and the edit page', $copy->getSkuAsText() === '' && $shownSku($copy) === '');
    check('The original’s SKU is shown on the edit page', $shownSku($original) === $original->sku);
    check('Only the original is found by its SKU', array_map(intval(...), Voucher::find()->sku($original->sku)->status(null)->ids()) === [$original->id]);
    check('The original is unchanged', $load($original->id)->getStatus() === Voucher::STATUS_LIVE && $pluginSku($original->id) === $original->sku && $commerceSku($original->id) === $original->sku);

    $siteIds = $original->getSupportedSites();

    foreach ($siteIds as $siteId) {
        $siteCopy = $load($copyId, $siteId);
        check("The copy is disabled, with its temporary SKU, on site $siteId", $siteCopy && $siteCopy->getStatus() === Voucher::STATUS_DISABLED && $siteCopy->getSkuAsText() === '');
    }

    // Adding a site resaves every voucher like this
    $elements->resaveElements(Voucher::find()->id($copyId)->siteId($template->siteId)->status(null));
    check('Resaving a copy keeps its temporary SKU', $hasTemporarySku($copyId));
    check('The original can still be saved after its copy is resaved', $save($load($original->id)));

    $copy = $load($copyId);
    $copy->enabled = true;
    check('A copy can’t be enabled without a SKU of its own', !$save($copy) && $copy->hasErrors('sku'));

    $copy = $load($copyId);
    $copy->enabled = true;
    check('Custom code can’t enable a copy without a SKU of its own', !$elements->saveElement($copy) && $copy->hasErrors('sku'));

    $copy = $load($copyId);
    $copy->title .= ' changed';
    check('A copy can be changed without a SKU while it’s disabled, as in a slideout', $save($copy) && $hasTemporarySku($copyId));

    $copy = $load($copyId);
    $copy->sku = $original->sku;
    check('A disabled copy can’t be given a SKU that’s taken', !$save($copy) && $copy->hasErrors('sku') && $hasTemporarySku($copyId));

    $copy = $load($copyId);
    $copy->enabled = true;
    $copy->sku = $prefix . '-A-NEW';
    check('A copy can be enabled with a SKU of its own', $save($copy) && $canBeBought($load($copyId)));
    check('The new SKU is saved in both tables', $pluginSku($copyId) === $prefix . '-A-NEW' && $commerceSku($copyId) === $prefix . '-A-NEW');
    check('The original can still be saved after its copy is enabled', $save($load($original->id)));

    $disabledId = $duplicate($newVoucher($prefix . '-B', false)->id);
    check('A copy of a disabled voucher is disabled, with a temporary SKU', $load($disabledId)->getStatus() === Voucher::STATUS_DISABLED && $hasTemporarySku($disabledId));

    if (count($siteIds) > 1) {
        // A slideout can enable a voucher for another site only, which saves it in the default scenario
        $original = $newVoucher($prefix . '-J');
        $copyId = $duplicate($original->id);
        $copy = $load($copyId);
        $copy->enabled = true;
        $copy->setEnabledForSite(array_map(fn(int $siteId): bool => $siteId !== $copy->siteId, array_combine($siteIds, $siteIds)));
        check('A copy can’t be enabled for another site only without a SKU of its own', !$save($copy) && $copy->hasErrors('sku') && $load($copyId)->enabled === false);

        // As it is between adding a site and its resave job finishing
        $original = $newVoucher($prefix . '-C');
        $otherSiteId = array_values(array_diff($siteIds, [$original->siteId]))[0];
        Db::delete('{{%elements_sites}}', ['elementId' => $original->id, 'siteId' => $otherSiteId]);
        $copyId = $duplicate($original->id);
        check('A copy of a voucher that’s missing from a site is disabled, with a temporary SKU', $load($copyId)->getStatus() === Voucher::STATUS_DISABLED && $hasTemporarySku($copyId));

        $copyId = $duplicate($original->id, ['sku' => $prefix . '-C-NEW']);
        check('A copy of that voucher keeps a SKU that custom code gave it', $canBeBought($load($copyId)) && $pluginSku($copyId) === $prefix . '-C-NEW');

        $copyId = $duplicate($newVoucher($prefix . '-K')->id, ['siteAttributes' => [$template->siteId => ['sku' => $prefix . '-K-NEW']]]);
        check('A copy keeps a SKU that custom code gave it for its first site', $canBeBought($load($copyId)) && $pluginSku($copyId) === $prefix . '-K-NEW');
    } else {
        fwrite(STDOUT, "Copies on several sites: SKIPPED, as the voucher type has one site\n");
    }

    // Custom code
    $original = $newVoucher($prefix . '-D');
    $copy = $load($duplicate($original->id, ['sku' => $prefix . '-D-NEW']));
    check('A copy that custom code gives its own SKU stays live and keeps it', $canBeBought($copy) && $copy->sku === $prefix . '-D-NEW');

    $copy = $elements->duplicateElement($load($original->id), ['sku' => $prefix . '-D-AGAIN']);
    check('Custom code can save the copy it was given again', $save($copy) && $canBeBought($load($copy->id)));
    check('The copy’s own SKU is saved in both tables', $pluginSku($copy->id) === $prefix . '-D-AGAIN' && $commerceSku($copy->id) === $prefix . '-D-AGAIN');

    // A voucher that was already on sale with a temporary SKU
    $existing = $newVoucher($prefix . '-L');
    $temporarySku = PurchasableHelper::tempSku();
    Db::update('{{%giftvoucher_vouchers}}', ['sku' => $temporarySku], ['id' => $existing->id]);
    Db::update('{{%commerce_purchasables}}', ['sku' => $temporarySku], ['id' => $existing->id]);
    $existing = $load($existing->id);
    check('Its temporary SKU is shown on the edit page', $shownSku($existing) === $temporarySku);
    check('A voucher already on sale with a temporary SKU still saves on the edit page', $post('save', $existing, ['sku' => $shownSku($existing)])['success'] && $canBeBought($load($existing->id)) && $pluginSku($existing->id) === $temporarySku);
    $elements->resaveElements(Voucher::find()->id($existing->id)->siteId($template->siteId)->status(null));
    check('It’s still on sale after a resave', $canBeBought($load($existing->id)) && $pluginSku($existing->id) === $temporarySku && $commerceSku($existing->id) === $temporarySku);

    // Vouchers that already share a SKU
    $first = $newVoucher($prefix . '-E');
    $second = $newVoucher($prefix . '-E');
    $elements->resaveElements(Voucher::find()->id([$first->id, $second->id])->siteId($template->siteId)->status(null));

    foreach ([$first->id, $second->id] as $id) {
        check("Voucher $id stays live and keeps the SKU it shares", $canBeBought($load($id)) && $pluginSku($id) === $prefix . '-E' && $commerceSku($id) === $prefix . '-E');
    }

    // Save as a new gift voucher
    foreach ([
        'the same SKU' => [$prefix . '-F', []],
        'the same SKU in another case' => [$prefix . '-G', ['sku' => strtolower($prefix . '-G')]],
        'the same SKU, turned off' => [$prefix . '-H', ['enabled' => '']],
    ] as $label => [$sku, $body]) {
        $original = $newVoucher($sku);
        $copyId = $saveAsNew($original, $body);
        check("Saving as a new voucher with $label saves it disabled, with a temporary SKU", $load($copyId)->getStatus() === Voucher::STATUS_DISABLED && $hasTemporarySku($copyId));
        check("The original can still be saved after saving a new one with $label", $save($load($original->id)));
    }

    $other = $newVoucher($prefix . '-M');
    $copyId = $saveAsNew($newVoucher($prefix . '-N'), ['sku' => $other->sku]);
    check('Saving as a new voucher with another voucher’s SKU saves it disabled, with a temporary SKU', $load($copyId)->getStatus() === Voucher::STATUS_DISABLED && $hasTemporarySku($copyId));
    check('The other voucher can still be saved', $save($load($other->id)));

    $data = $post('duplicate', $load($other->id), ['sku' => str_repeat('A', 256)]);
    check('Saving as a new voucher with a SKU that’s too long is refused, with an error on SKU', !$data['success'] && isset($data['errors']['sku']));

    // An automatic SKU that comes out the same for the copy. The type isn't saved.
    $voucherType->skuFormat = '{title}';
    $original = $newVoucher($prefix . '-O');
    $copyId = $duplicate($original->id);
    $copy = $load($copyId);
    $data = $post('save', $copy, ['sku' => $shownSku($copy), 'enabled' => '']);
    check('A disabled copy can’t be given the original’s SKU by the automatic format', !$data['success'] && isset($data['errors']['sku']) && $hasTemporarySku($copyId));
    check('The original can still be saved after that', $save($load($original->id)));
    $data = $post('save', $copy, ['title' => $prefix . '-O-NEW', 'sku' => $shownSku($copy), 'enabled' => '']);
    check('The automatic format gives a disabled copy a new SKU', $data['success'] && $pluginSku($copyId) === $prefix . '-O-NEW' && $commerceSku($copyId) === $prefix . '-O-NEW');
    $voucherType->skuFormat = $originalSkuFormat;

    $original = $newVoucher($prefix . '-I');
    $copyId = $saveAsNew($original, ['sku' => $prefix . '-I-NEW']);
    check('Saving as a new voucher with its own SKU saves it live', $canBeBought($load($copyId)) && $pluginSku($copyId) === $prefix . '-I-NEW' && $commerceSku($copyId) === $prefix . '-I-NEW');
} finally {
    $voucherType->skuFormat = $originalSkuFormat;
    $transaction->rollBack();
    ob_end_clean();
}

exit($failures ? 1 : 0);
