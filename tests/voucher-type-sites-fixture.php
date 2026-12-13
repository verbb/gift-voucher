<?php
// Run against a development Craft application with Gift Voucher installed and more than one site, where a voucher type
// is enabled for only some sites (for example after applying project config that lists fewer sites for the type).
// Nothing is saved.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherTypeHandle = getenv('GIFT_VOUCHER_TEST_VOUCHER_TYPE');
$unsupportedSiteHandle = getenv('GIFT_VOUCHER_TEST_UNSUPPORTED_SITE');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
$userId = (int)(getenv('GIFT_VOUCHER_TEST_USER_ID') ?: 1);
if (!$craftPath || !$voucherTypeHandle || !$unsupportedSiteHandle || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT, GIFT_VOUCHER_TEST_VOUCHER_TYPE, GIFT_VOUCHER_TEST_UNSUPPORTED_SITE and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\elements\User;
use craft\web\Request;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\controllers\VouchersController;
use verbb\giftvoucher\helpers\VoucherHelper;
use yii\web\BadRequestHttpException;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

$sites = Craft::$app->getSites();
$voucherType = GiftVoucher::$plugin->getVoucherTypes()->getVoucherTypeByHandle($voucherTypeHandle);
$unsupportedSite = $sites->getSiteByHandle($unsupportedSiteHandle);
$voucher = GiftVoucher::$plugin->getVouchers()->getVoucherById($voucherId);
$user = User::find()->id($userId)->status(null)->one();
if (!$voucherType || !$unsupportedSite || !$voucher || !$user) {
    throw new RuntimeException('The voucher type, site, voucher or user was not found.');
}
$voucherTypeSiteIds = array_keys($voucherType->getSiteSettings());
if (!$voucherTypeSiteIds || in_array($unsupportedSite->id, $voucherTypeSiteIds) || $voucher->typeId !== $voucherType->id) {
    throw new RuntimeException('The voucher type must be enabled for some sites but not the given one, and the voucher must belong to it.');
}
Craft::$app->getUser()->setIdentity($user);

// Prepare the edit page's variables the way `actionEdit()` does for a URL that names the unsupported site.
$prepEditVariables = static function(array $variables): array {
    $controller = (new ReflectionClass(VouchersController::class))->newInstanceWithoutConstructor();
    $method = new ReflectionMethod($controller, '_prepEditVoucherVariables');
    $args = [&$variables];
    $method->invokeArgs($controller, $args);
    return $variables;
};

$variables = $prepEditVariables([
    'voucherTypeHandle' => $voucherType->handle,
    'voucherId' => null,
    'voucher' => null,
    'site' => $unsupportedSite,
]);
check('The edit page only offers the voucher type’s sites', !array_diff($variables['siteIds'], $voucherTypeSiteIds));
check('A new voucher requested for an unsupported site uses a supported site', in_array($variables['site']->id, $voucherTypeSiteIds) && $variables['voucher']->siteId === $variables['site']->id);

// The edit page's site menu selects the first editable site in `siteIds` (site sort order), so the fallback must match it.
$menuSites = array_values(array_filter($sites->getEditableSites(), fn($site) => in_array($site->id, $variables['siteIds'])));
check('The fallback site is the one the edit page’s site menu selects', $menuSites && $menuSites[0]->id === $variables['site']->id);

try {
    $variables = $prepEditVariables([
        'voucherTypeHandle' => $voucherType->handle,
        'voucherId' => $voucher->id,
        'voucher' => null,
        'site' => $unsupportedSite,
    ]);
    $loaded = $variables['voucher']->id === $voucher->id && in_array($variables['voucher']->siteId, $voucherTypeSiteIds);
} catch (Throwable $e) {
    $loaded = false;
}
check('An existing voucher requested for an unsupported site opens in a supported site', $loaded);

$request = new Request();
$request->setBodyParams(['typeId' => $voucherType->id, 'siteId' => (string)$unsupportedSite->id]);
try {
    VoucherHelper::voucherFromPost($request);
    $rejected = false;
} catch (BadRequestHttpException $e) {
    $rejected = true;
}
check('Saving a new voucher to an unsupported site is rejected before the element is saved', $rejected);

$request = new Request();
$request->setBodyParams(['typeId' => $voucherType->id, 'siteId' => (string)$voucherTypeSiteIds[0]]);
check('A new voucher can still be posted to a supported site', VoucherHelper::voucherFromPost($request)->siteId === $voucherTypeSiteIds[0]);
