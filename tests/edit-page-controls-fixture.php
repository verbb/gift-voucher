<?php
// Run against a development Craft application with Craft Pro, Commerce and Gift Voucher installed. Every change is rolled back.
// Checks that the voucher and code edit pages have what "Copy value from site…" and dismissible tips need. Pressing them needs a
// browser. Adds its own sites, field, voucher type, staff users and code layout.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');

if (!$craftPath) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT for a development site.');
}

// Boot the web application, so the edit pages' own actions run with their permissions and templates.
$_SERVER = array_merge($_SERVER, ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/gift-voucher/vouchers', 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => $craftPath . '/web/index.php', 'HTTP_HOST' => 'localhost', 'SERVER_NAME' => 'localhost', 'SERVER_PORT' => '80', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'fixture']);
ob_start();
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

use craft\commerce\Plugin as Commerce;
use craft\db\Query;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\Heading;
use craft\fieldlayoutelements\HorizontalRule;
use craft\fieldlayoutelements\Tip;
use craft\fieldlayoutelements\TitleField;
use craft\fields\PlainText;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Site;
use craft\web\Request;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;
use craft\web\View;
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
$sites = $app->getSites();
$suffix = bin2hex(random_bytes(4));
$primarySite = $sites->getPrimarySite();

// This script never runs the request that writes project config, so the site, field, type and code layout only exist in memory.
// The transaction rolls back the records the project config handlers write. It's also rolled back if the script stops early.
$app->getProjectConfig()->writeYamlAutomatically = false;
$transaction = $app->getDb()->beginTransaction();

try {
    $newSite = static function(string $handle) use ($sites, $primarySite, $suffix): Site {
        $site = new Site(['groupId' => $primarySite->groupId, 'name' => "Fixture $handle", 'handle' => $handle . $suffix, 'language' => 'fr', 'hasUrls' => false, 'primary' => false, 'enabled' => true]);
        saved($sites->saveSite($site), $site);

        return $site;
    };
    $secondSite = $newSite('gvSecond');
    $addedSite = $newSite('gvAdded');
    // Staff can't edit this one
    $newSite('gvOther');
    // Craft remembers whether there's more than one site.
    $app->getIsMultiSite(true);
    $app->getIsMultiSite(true, true);

    $newLayout = static function(string $type, array $layoutElements): FieldLayout {
        $layout = new FieldLayout(['type' => $type]);
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
        $tab->setElements($layoutElements);
        $layout->setTabs([$tab]);

        return $layout;
    };
    $field = new PlainText(['name' => 'Text', 'handle' => 'text' . $suffix, 'translationMethod' => 'site']);
    saved($app->getFields()->saveField($field), $field);
    // Recent versions of Craft show nothing for a blank tip.
    $layoutElements = static fn(): array => [new CustomField($field), new Heading(['heading' => 'Heading']), new HorizontalRule(), new Tip(['tip' => 'Fixture tip', 'dismissible' => true]), new Tip(['tip' => 'Fixture warning', 'dismissible' => true, 'style' => Tip::STYLE_WARNING]), new Tip(['tip' => ''])];
    $app->getProjectConfig()->set(Codes::CONFIG_FIELDLAYOUT_KEY, [StringHelper::UUID() => $newLayout(Code::class, $layoutElements())->getConfig()]);

    $voucherType = new VoucherType(['name' => 'Fixture', 'handle' => 'gvControls' . $suffix]);
    // A voucher type needs settings for every site
    $siteIds = $sites->getAllSiteIds();
    $voucherType->setSiteSettings(array_combine($siteIds, array_map(static fn(int $id) => new VoucherTypeSite(['siteId' => $id, 'hasUrls' => false]), $siteIds)));
    $voucherType->setFieldLayout($newLayout(Voucher::class, [new TitleField(), ...$layoutElements()]));
    saved($plugin->getVoucherTypes()->saveVoucherType($voucherType), $voucherType);

    $commerce = Commerce::getInstance();
    $store = $commerce->getStores()->getStoreBySiteId($primarySite->id);
    $voucher = new Voucher(['typeId' => $voucherType->id, 'siteId' => $primarySite->id, 'title' => 'Fixture', 'sku' => 'CONTROLS-' . $suffix, 'price' => 50.0, 'customAmount' => 0.0, 'enabled' => true, 'taxCategoryId' => $commerce->getTaxCategories()->getDefaultTaxCategory()->id, 'shippingCategoryId' => $commerce->getShippingCategories()->getDefaultShippingCategory($store->id)->id]);
    saved($elements->saveElement($voucher), $voucher);
    // A site that was only just added to the voucher type has no vouchers until Craft's queue saves them there.
    Db::delete('{{%elements_sites}}', ['elementId' => $voucher->id, 'siteId' => $addedSite->id]);
    $code = new Code(['voucherId' => $voucher->id, 'codeKey' => 'CONTROLS' . strtoupper($suffix), 'originalAmount' => 50, 'currentAmount' => 50, 'enabled' => true]);
    saved($elements->saveElement($code), $code);

    $newStaff = static function(array $staffSites) use ($app, $elements, $voucherType): User {
        $user = new User(['username' => 'fixture-' . bin2hex(random_bytes(4)), 'email' => bin2hex(random_bytes(4)) . '@example.test', 'active' => true]);
        saved($elements->saveElement($user, false), $user);
        $permissions = ['accesscp', 'accessplugin-gift-voucher', 'giftvoucher-managecodes', 'giftvoucher-managevouchers', "giftvoucher-managevouchertype:$voucherType->uid", ...array_map(static fn(Site $site): string => "editsite:$site->uid", $staffSites)];
        $app->getUserPermissions()->saveUserPermissions($user->id, $permissions);

        return User::find()->id($user->id)->status(null)->one();
    };
    $staff = $newStaff([$primarySite, $secondSite, $addedSite]);

    // The whole edit page as a staff member gets it, with its scripts
    $page = static function(string $action, array $params, User $user) use ($app, $plugin, $sites): string {
        $request = new Request(['cookieValidationKey' => 'fixture', 'enableCsrfValidation' => false, 'isConsoleRequest' => false]);
        $request->setIsCpRequest(true);
        $app->set('request', $request);
        $app->set('response', new Response());
        // Forget the last page's scripts
        $app->getView()->clear();
        $app->getUser()->setIdentity($user);
        // Craft remembers the sites staff can edit.
        (fn() => $this->_editableSiteIds = null)->call($sites);

        try {
            $template = $plugin->runAction($action, $params)->getBehavior(TemplateResponseBehavior::NAME);

            return $app->getView()->renderPageTemplate($template->template, $template->variables, View::TEMPLATE_MODE_CP);
        } finally {
            $app->controller = null;
        }
    };
    $voucherPage = static fn(User $user, Site $site, array $params = []): string => $page('vouchers/edit', $params + ['voucherTypeHandle' => $voucherType->handle, 'voucherId' => $voucher->id, 'siteHandle' => $site->handle], $user);

    $matches = static function(string $html, string $query): array {
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?>' . $html);

        return iterator_to_array((new DOMXPath($document))->query($query));
    };
    // The ID Craft would remember for each dismissible tip on a page
    $tipIds = static fn(string $html): array => array_map(static fn(DOMElement $button): string => $button->getAttribute('data-layout-element'), $matches($html, '//*[@id="fields"]//button[contains(@class, "tip-dismiss-btn")]/ancestor::*[@data-layout-element][1]'));
    $dismissible = static fn(FieldLayout $layout): array => array_values(array_map(static fn(Tip $tip): string => $tip->uid, array_filter($layout->getTabs()[0]->getElements(), static fn($element): bool => $element instanceof Tip && $element->dismissible)));
    $offersCopy = static fn(string $html): bool => $matches($html, '//*[@data-cross-site-copy]') !== [];
    $respondsTo = static fn(string $html, string $selector): bool => (bool)preg_match('/\$bod\.on\(\'\w+\', \'' . preg_quote($selector, '/') . '\'/', $html);

    $copySiteIds = static function(string $html): array {
        $ids = preg_match('/siteIds: (\[[\d,]*\])/', $html, $match) ? json_decode($match[1]) : [];
        sort($ids);

        return $ids;
    };

    $html = $page('codes/edit', ['codeId' => $code->id], $staff);
    $shown = array_filter($code->getFieldLayout()->getTabs()[0]->getElements(), static fn($element): bool => (bool)$element->formHtml($code));
    check('Every layout element on the code page has its ID', count($shown) >= 5 && !array_filter($shown, static fn($element): bool => count($matches($html, "//*[@id='fields']//*[@data-layout-element='$element->uid']")) !== 1));
    check('Each dismissible tip on the code page has its own ID', count($dismissible($code->getFieldLayout())) === 2 && $tipIds($html) === $dismissible($code->getFieldLayout()));
    check('The code page responds to Dismiss', $respondsTo($html, '.tip-dismiss-btn'));
    check('So does the page for a new code', $respondsTo($page('codes/edit', [], $staff), '.tip-dismiss-btn'));

    // Craft 5.6 added the copy option
    $hasCopyOption = method_exists(Voucher::class, 'getIsCrossSiteCopyable');

    foreach (['first' => $primarySite, 'second' => $secondSite] as $label => $site) {
        $html = $voucherPage($staff, $site);
        check("Each dismissible tip on the $label site’s voucher page has its own ID", $tipIds($html) === $dismissible($voucher->getFieldLayout()));
        check("The $label site’s voucher page responds to Dismiss", $respondsTo($html, '.tip-dismiss-btn'));
        check("The $label site’s voucher page responds to Copy value from site", $offersCopy($html) === $hasCopyOption && $respondsTo($html, '[data-cross-site-copy]'));
        check('It copies to that site, from the sites the voucher is on that the user can edit', str_contains($html, "siteId: $site->id }") && $copySiteIds($html) === [$primarySite->id, $secondSite->id]);
    }

    // A refused save shows the page again with the voucher it couldn't save.
    $voucher->title = '';
    $html = $voucherPage($staff, $primarySite, ['voucher' => $voucher]);
    check('The page after a refused save responds to both', $respondsTo($html, '.tip-dismiss-btn') && $respondsTo($html, '[data-cross-site-copy]'));

    $html = $voucherPage($staff, $primarySite, ['voucherId' => null]);
    check('A new voucher’s page responds to Dismiss, and has nothing to copy', $respondsTo($html, '.tip-dismiss-btn') && !$offersCopy($html) && !$respondsTo($html, '[data-cross-site-copy]'));

    $html = $voucherPage($newStaff([$primarySite]), $primarySite);
    check('Someone who can edit one site has nothing to copy either', !$offersCopy($html) && !$respondsTo($html, '[data-cross-site-copy]'));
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
check('Nothing is left behind', !$left('{{%sites}}') && !$left('{{%fields}}') && !$left('{{%giftvoucher_vouchertypes}}'));

exit($failures ? 1 : 0);
