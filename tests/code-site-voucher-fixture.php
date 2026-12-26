<?php
// Run against a development Craft application with Commerce and Gift Voucher installed and more than one site. Limits the voucher
// type to a site other than the primary one, as project config can, then saves a code for one of its vouchers and generates
// codes as control panel staff. Every change is rolled back.
// The code field layout must have no required fields, as the control panel validates them when it saves.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherTypeHandle = getenv('GIFT_VOUCHER_TEST_VOUCHER_TYPE');

if (!$craftPath || !$voucherTypeHandle) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_TYPE for a development site.');
}

// Boot the web application, so the real controller and form run.
$_SERVER = array_merge($_SERVER, ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/gift-voucher/codes', 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => $craftPath . '/web/index.php', 'HTTP_HOST' => 'localhost', 'SERVER_NAME' => 'localhost', 'SERVER_PORT' => '80', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'fixture']);
ob_start();
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

use craft\commerce\Plugin as Commerce;
use craft\commerce\web\twig\Extension as CommerceExtension;
use craft\elements\User;
use craft\helpers\App;
use craft\helpers\Db;
use craft\web\Request;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;
use craft\web\View;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\services\VoucherTypes;

$failures = 0;

function check(string $name, bool $condition): void
{
    global $failures;
    $failures += $condition ? 0 : 1;
    fwrite(STDOUT, $name . ': ' . ($condition ? 'PASS' : 'FAIL') . "\n");
}

$plugin = GiftVoucher::$plugin;
// Plugins choose their console controllers when PHP runs from the command line.
$plugin->controllerNamespace = 'verbb\\giftvoucher\\controllers';
$sites = $app->getSites();
$primarySite = $sites->getPrimarySite();
$otherSiteIds = array_values(array_diff($sites->getAllSiteIds(), [$primarySite->id]));
$voucherType = $plugin->getVoucherTypes()->getVoucherTypeByHandle($voucherTypeHandle);

if (!$voucherType || !$otherSiteIds) {
    throw new RuntimeException('The voucher type must exist, and the site must have more than one site.');
}

$transaction = $app->getDb()->beginTransaction();

try {
    Db::delete('{{%giftvoucher_vouchertypes_sites}}', ['voucherTypeId' => $voucherType->id]);
    Db::insert('{{%giftvoucher_vouchertypes_sites}}', ['voucherTypeId' => $voucherType->id, 'siteId' => $otherSiteIds[0], 'hasUrls' => false]);
    // Forget the sites it was loaded with
    $plugin->set('voucherTypes', VoucherTypes::class);

    $commerce = Commerce::getInstance();
    $voucher = new Voucher([
        'typeId' => $voucherType->id,
        'siteId' => $otherSiteIds[0],
        'title' => 'Code site voucher fixture',
        'sku' => 'CODE-SITE-VOUCHER-' . bin2hex(random_bytes(6)),
        'price' => 50,
        'enabled' => true,
        'taxCategoryId' => $commerce->getTaxCategories()->getDefaultTaxCategory()->id,
        'shippingCategoryId' => $commerce->getShippingCategories()->getDefaultShippingCategory($commerce->getStores()->getStoreBySiteId($otherSiteIds[0])->id)->id,
    ]);

    if (!$app->getElements()->saveElement($voucher)) {
        throw new RuntimeException(json_encode($voucher->getErrors()));
    }

    $code = new Code(['voucherId' => $voucher->id, 'codeKey' => 'SITE' . strtoupper(bin2hex(random_bytes(6))), 'originalAmount' => 50, 'currentAmount' => 50, 'enabled' => true]);

    if (!$app->getElements()->saveElement($code)) {
        throw new RuntimeException(json_encode($code->getErrors()));
    }

    $user = new User(['username' => 'fixture-' . bin2hex(random_bytes(4)), 'email' => bin2hex(random_bytes(4)) . '@example.test', 'active' => true]);

    if (!$app->getElements()->saveElement($user, false) || !$app->getUserPermissions()->saveUserPermissions($user->id, ['accesscp', 'accessplugin-gift-voucher', 'giftvoucher-managecodes', 'giftvoucher-bulkgeneratecodes'])) {
        throw new RuntimeException('Unable to save the test user.');
    }

    $user = User::find()->id($user->id)->status(null)->one();
    $newRequest = static function(?array $body = null) use ($app, $user, $sites, $primarySite): void {
        $request = new Request(['cookieValidationKey' => 'fixture', 'enableCsrfValidation' => false, 'isConsoleRequest' => false]);
        $request->setIsCpRequest(true);

        if ($body !== null) {
            $request->getHeaders()->set('X-Http-Method-Override', 'POST');
            $request->setBodyParams($body);
        }

        $app->set('request', $request);
        $app->set('response', new Response());
        $app->set('view', App::viewConfig());
        // Commerce only adds its filters to the view it started with.
        $app->getView()->registerTwigExtension(new CommerceExtension());
        $app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
        $app->getUser()->setIdentity($user);
        $app->getUrlManager()->setRouteParams([], false);
        // The current site for every control panel request
        $sites->setCurrentSite($primarySite);
    };
    // The voucher IDs a browser would post from the code edit page
    $postedVoucherIds = static function() use ($app, $plugin, $newRequest, $code): array {
        $newRequest();
        $response = $plugin->runAction('codes/edit', ['codeId' => $code->id]);
        $variables = $response->getBehavior(TemplateResponseBehavior::NAME)->variables;
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?><form>' . $app->getView()->renderTemplate('gift-voucher/codes/_fields', $variables) . '</form>');
        $ids = [];

        foreach ($document->getElementsByTagName('input') as $input) {
            if ($input->getAttribute('name') === 'voucher[]') {
                $ids[] = $input->getAttribute('value');
            }
        }

        return $ids;
    };
    $save = static function(array $voucherIds, string $amount) use ($plugin, $newRequest, $code): bool {
        $newRequest(['codeId' => (string)$code->id, 'voucher' => $voucherIds ?: '', 'enabled' => '1', 'originalAmount' => '50', 'currentAmount' => $amount]);

        return $plugin->runAction('codes/save') !== null;
    };
    $generate = static function() use ($plugin, $newRequest, $voucher): int {
        $count = static fn(): int => (int)Code::find()->voucherId($voucher->id)->status(null)->count();
        $before = $count();
        $newRequest(['amount' => '2', 'voucherAmount' => '25', 'voucher' => [(string)$voucher->id]]);
        $plugin->runAction('codes/bulk-generate-submit');

        return $count() - $before;
    };

    check('The voucher isn’t on the primary site', !Voucher::find()->id($voucher->id)->siteId($primarySite->id)->status(null)->exists());

    $voucherIds = $postedVoucherIds();
    check('Edit page: the Voucher field has the code’s voucher, once', $voucherIds === [(string)$voucher->id]);
    check('Edit page: a new amount saves', $save($voucherIds, '60'));

    $saved = Code::find()->id($code->id)->status(null)->one();
    check('Edit page: the amount and voucher are stored', $saved->currentAmount === 60.0 && $saved->voucherId === $voucher->id);
    check('Bulk Generate: the codes are created', $generate() === 2);

    $app->getElements()->deleteElement($voucher);
    check('A deleted voucher still leaves the field empty', $postedVoucherIds() === []);
    check('A code still needs a voucher', !$save([], '70'));
    check('Bulk Generate: a deleted voucher is still refused', $generate() === 0);
} finally {
    $transaction->rollBack();
    ob_end_clean();
}

exit($failures ? 1 : 0);
