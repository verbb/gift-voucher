<?php
// Run against a development Craft application with Craft Pro, Commerce and Gift Voucher installed. Every change is rolled back.
// Checks vouchers whose type is only enabled for a site that isn't the primary one: deleting one from its edit page, who can do
// that, changing the type's URL format, and deleting the type. Adds its own second site, so it doesn't need a multi-site install.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');

if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}

// Boot the web application, so the real controller runs with its permissions and responses.
$_SERVER = array_merge($_SERVER, ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/gift-voucher/vouchers', 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => $craftPath . '/web/index.php', 'HTTP_HOST' => 'localhost', 'SERVER_NAME' => 'localhost', 'SERVER_PORT' => '80', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'fixture']);
ob_start();
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

use craft\db\Query;
use craft\elements\User;
use craft\fieldlayoutelements\TitleField;
use craft\helpers\StringHelper;
use craft\models\Site;
use craft\web\Request;
use craft\web\Response;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\services\VoucherTypes;
use yii\web\ForbiddenHttpException;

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
$elements = $app->getElements();
$projectConfig = $app->getProjectConfig();
$suffix = bin2hex(random_bytes(4));

// This script never runs the request that writes project config, so the site and voucher type only exist in memory.
// The transaction rolls back the records the project config handlers write.
$transaction = $app->getDb()->beginTransaction();

try {
    $source = Voucher::find()->id($voucherId)->status(null)->one();
    $primarySite = $app->getSites()->getPrimarySite();
    $site = new Site(['groupId' => $primarySite->groupId, 'name' => 'Other site', 'handle' => 'gvOther' . $suffix, 'language' => 'en-US', 'hasUrls' => true, 'baseUrl' => 'https://other.example.test/', 'primary' => false]);

    if (!$app->getSites()->saveSite($site)) {
        throw new RuntimeException(json_encode($site->getErrors()));
    }

    // Craft remembers whether there's more than one site, and leaves the site out of its queries when there isn't.
    $app->getIsMultiSite(true);
    $app->getIsMultiSite(true, true);

    // The control panel's form always includes every site, so this uses project config, as a deployed change does.
    $typeUid = StringHelper::UUID();
    $typeConfig = [
        'name' => 'Other site ' . $suffix,
        'handle' => 'gvOtherType' . $suffix,
        'skuFormat' => '',
        'descriptionFormat' => '{title}',
        'siteSettings' => [$site->uid => ['hasUrls' => true, 'uriFormat' => 'gv-old/{slug}', 'template' => 'voucher']],
        'voucherFieldLayouts' => [StringHelper::UUID() => ['tabs' => [['name' => 'Content', 'uid' => StringHelper::UUID(), 'elements' => [['type' => TitleField::class, 'uid' => StringHelper::UUID()]]]]]],
    ];
    $projectConfig->set(VoucherTypes::CONFIG_VOUCHERTYPES_KEY . '.' . $typeUid, $typeConfig);

    foreach (['gvPrimaryType' => [$primarySite->uid], 'gvBothType' => [$primarySite->uid, $site->uid]] as $handle => $siteUids) {
        $projectConfig->set(VoucherTypes::CONFIG_VOUCHERTYPES_KEY . '.' . StringHelper::UUID(), [
            'name' => $handle . $suffix,
            'handle' => $handle . $suffix,
            'siteSettings' => array_fill_keys($siteUids, ['hasUrls' => false, 'uriFormat' => null, 'template' => null]),
            'voucherFieldLayouts' => [StringHelper::UUID() => ['tabs' => [['name' => 'Content', 'uid' => StringHelper::UUID(), 'elements' => [['type' => TitleField::class, 'uid' => StringHelper::UUID()]]]]]],
        ] + $typeConfig);
    }

    // The plugin remembers its voucher types for the length of a request.
    (fn() => $this->_voucherTypes = null)->call($plugin->getVoucherTypes());
    $otherType = $plugin->getVoucherTypes()->getVoucherTypeByHandle($typeConfig['handle']);
    $primaryType = $plugin->getVoucherTypes()->getVoucherTypeByHandle('gvPrimaryType' . $suffix);
    $bothType = $plugin->getVoucherTypes()->getVoucherTypeByHandle('gvBothType' . $suffix);

    $newVoucher = static function(int $typeId, int $siteId) use ($elements, $source): Voucher {
        $key = bin2hex(random_bytes(4));
        $voucher = new Voucher(['typeId' => $typeId, 'siteId' => $siteId, 'title' => 'Other site ' . $key, 'slug' => 'other-site-' . $key, 'sku' => 'OTHER-SITE-' . $key, 'price' => 10, 'enabled' => true, 'taxCategoryId' => $source->taxCategoryId, 'shippingCategoryId' => $source->shippingCategoryId]);

        if (!$elements->saveElement($voucher)) {
            throw new RuntimeException(json_encode($voucher->getErrors()));
        }

        return $voucher;
    };
    $newUser = static function(array $permissions) use ($app, $elements): User {
        $user = new User(['username' => 'fixture-' . bin2hex(random_bytes(4)), 'email' => bin2hex(random_bytes(4)) . '@example.test', 'active' => true]);

        if (!$elements->saveElement($user, false) || !$app->getUserPermissions()->saveUserPermissions($user->id, $permissions)) {
            throw new RuntimeException('Unable to save the test user.');
        }

        return User::find()->id($user->id)->status(null)->one();
    };
    // Choose Delete on the edit page. Returns the error, if there was one.
    $delete = static function(User $user, int $id, int|string|null $siteId) use ($app, $plugin): ?Throwable {
        $request = new Request(['cookieValidationKey' => 'fixture', 'enableCsrfValidation' => false, 'isConsoleRequest' => false]);
        $request->setIsCpRequest(true);
        $request->getHeaders()->set('Accept', 'application/json');
        $request->getHeaders()->set('X-Http-Method-Override', 'POST');
        $request->setBodyParams(['voucherId' => $id] + ($siteId ? ['siteId' => $siteId] : []));
        $app->set('request', $request);
        $app->set('response', new Response());
        $app->getUser()->setIdentity($user);
        // Craft remembers the user's sites for the length of a request.
        (fn() => $this->_editableSiteIds = null)->call($app->getSites());

        try {
            $plugin->runAction('vouchers/delete');
        } catch (Throwable $e) {
            return $e;
        } finally {
            $app->controller = null;
        }

        return null;
    };
    $siteIds = static fn(int $id): array => (new Query())->select(['siteId'])->from('{{%elements_sites}}')->where(['elementId' => $id])->column();
    // Whether the voucher is in the trash
    $trashed = static fn(int $id): bool => (new Query())->from('{{%elements}}')->where(['id' => $id])->andWhere(['not', ['dateDeleted' => null]])->exists();

    $permissions = ['accesscp', 'accessplugin-gift-voucher', 'giftvoucher-managevouchers'];
    $editPrimary = 'editsite:' . $primarySite->uid;
    $editOther = 'editsite:' . $site->uid;
    $manageTypes = ['giftvoucher-managevouchertype:' . $otherType->uid, 'giftvoucher-managevouchertype:' . $primaryType->uid, 'giftvoucher-managevouchertype:' . $bothType->uid];
    $staff = $newUser([...$permissions, ...$manageTypes, $editPrimary, $editOther]);
    $otherSiteStaff = $newUser([...$permissions, ...$manageTypes, $editOther]);
    $primarySiteStaff = $newUser([...$permissions, ...$manageTypes, $editPrimary]);
    $noSiteStaff = $newUser([...$permissions, ...$manageTypes]);
    $otherTypeStaff = $newUser([...$permissions, $editPrimary, $editOther]);
    $refused = static fn(?Throwable $error, int $id): bool => $error && str_contains($error->getMessage(), 'No voucher exists') && !$trashed($id);

    $voucher = $newVoucher($otherType->id, $site->id);
    check('The voucher is only on the other site', $siteIds($voucher->id) == [$site->id]);
    check('Staff without its voucher type can’t delete it', $delete($otherTypeStaff, $voucher->id, $site->id) instanceof ForbiddenHttpException && !$trashed($voucher->id));

    foreach (['its own site' => $site->id, 'the primary site' => $primarySite->id, 'no site' => null] as $posted => $siteId) {
        check("Staff who can only edit the primary site can’t delete it, posting {$posted}", $refused($delete($primarySiteStaff, $voucher->id, $siteId), $voucher->id));
        check("Staff who can’t edit any site can’t delete it, posting {$posted}", $refused($delete($noSiteStaff, $voucher->id, $siteId), $voucher->id));
    }

    check('It deletes from its edit page', $delete($staff, $voucher->id, $site->id) === null && $trashed($voucher->id));

    $voucher = $newVoucher($otherType->id, $site->id);
    check('Staff who can only edit its site can delete it', $delete($otherSiteStaff, $voucher->id, $site->id) === null && $trashed($voucher->id));

    $voucher = $newVoucher($otherType->id, $site->id);
    check('It deletes when the request has no site', $delete($staff, $voucher->id, null) === null && $trashed($voucher->id));

    $voucher = $newVoucher($primaryType->id, $primarySite->id);
    check('Another voucher is only on the primary site', $siteIds($voucher->id) == [$primarySite->id]);
    check('Staff who can only edit the other site can’t delete it there', $refused($delete($otherSiteStaff, $voucher->id, $primarySite->id), $voucher->id));

    $voucher = $newVoucher($primaryType->id, $primarySite->id);
    check('Staff who can’t edit any site can’t delete one on the primary site', $refused($delete($noSiteStaff, $voucher->id, $primarySite->id), $voucher->id));

    $voucher = $newVoucher($primaryType->id, $primarySite->id);
    check('Staff who can edit the primary site can delete one there', $delete($primarySiteStaff, $voucher->id, $primarySite->id) === null && $trashed($voucher->id));

    $voucher = $newVoucher($bothType->id, $primarySite->id);
    check('A third voucher is on both sites', count($siteIds($voucher->id)) === 2);
    check('Staff who can only edit the other site can delete one on both sites', $delete($otherSiteStaff, $voucher->id, $primarySite->id) === null && $trashed($voucher->id));

    $voucher = $newVoucher($bothType->id, $primarySite->id);
    check('Staff who can’t edit any site can’t delete one on both sites', $refused($delete($noSiteStaff, $voucher->id, $primarySite->id), $voucher->id));

    $voucher = $newVoucher($primaryType->id, $primarySite->id);
    check('A posted site that isn’t a number is ignored', $delete($staff, $voucher->id, 'text') === null && $trashed($voucher->id));
    check('A voucher that doesn’t exist is refused', str_contains((string)$delete($staff, $voucher->id, $primarySite->id)?->getMessage(), (string)$voucher->id));

    $voucher = $newVoucher($otherType->id, $site->id);
    $uri = static fn(): ?string => (new Query())->select(['uri'])->from('{{%elements_sites}}')->where(['elementId' => $voucher->id, 'siteId' => $site->id])->scalar() ?: null;
    check('The voucher uses the type’s URL format', $uri() === 'gv-old/' . $voucher->slug);
    // A deployed change is applied in a request that hasn't loaded the type yet.
    (fn() => $this->_voucherTypes = null)->call($plugin->getVoucherTypes());
    $typeConfig['siteSettings'][$site->uid]['uriFormat'] = 'gv-new/{slug}';
    $projectConfig->set(VoucherTypes::CONFIG_VOUCHERTYPES_KEY . '.' . $typeUid, $typeConfig);
    check('Changing the type’s URL format updates the voucher', $uri() === 'gv-new/' . $voucher->slug);

    $plugin->getVoucherTypes()->deleteVoucherTypeById($otherType->id);
    check('Deleting the type deletes the voucher', $trashed($voucher->id));
} finally {
    $app->controller = null;
    $transaction->rollBack();
    ob_end_clean();
}

exit($failures ? 1 : 0);
