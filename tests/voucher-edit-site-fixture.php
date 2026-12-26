<?php
// Run against a development Craft application with Gift Voucher installed and more than one site, with a voucher whose
// type is enabled for the primary site and the given one. Checks which site's voucher the edit page loads. Nothing is saved.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$siteHandle = getenv('GIFT_VOUCHER_TEST_SECOND_SITE');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
$userId = (int)(getenv('GIFT_VOUCHER_TEST_USER_ID') ?: 1);
if (!$craftPath || !$siteHandle || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT, GIFT_VOUCHER_TEST_SECOND_SITE and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\elements\User;
use craft\helpers\Cp;
use craft\web\Request;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\controllers\VouchersController;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

$sites = Craft::$app->getSites();
$primarySite = $sites->getPrimarySite();
$secondSite = $sites->getSiteByHandle($siteHandle);
$voucher = GiftVoucher::$plugin->getVouchers()->getVoucherById($voucherId, $primarySite->id);
$user = User::find()->id($userId)->status(null)->one();
if (!$secondSite || $secondSite->id === $primarySite->id || !$voucher || !$user) {
    throw new RuntimeException('The second site, voucher or user was not found.');
}
if (!isset($voucher->getType()->getSiteSettings()[$secondSite->id])) {
    throw new RuntimeException('The voucher type must be enabled for the second site.');
}
Craft::$app->getUser()->setIdentity($user);

$originalRequest = Craft::$app->getRequest();

// Prepare the edit page's variables the way `actionEdit()` does, for a URL with the given `site` param and path handle.
$prepEditVariables = static function(?string $siteParam, array $variables = []) use ($voucher): array {
    // Craft ignores the `site` param on a console request, which this would otherwise be.
    $request = new Request(['isConsoleRequest' => false]);
    $request->setQueryParams(array_filter(['site' => $siteParam]));
    Craft::$app->set('request', $request);

    // Craft keeps the requested site for the rest of the request, so each case needs it cleared.
    (new ReflectionProperty(Cp::class, '_requestedSite'))->setValue(null, null);

    $variables += [
        'voucherTypeHandle' => $voucher->getType()->handle,
        'voucherId' => $voucher->id,
        'voucher' => null,
    ];
    $controller = (new ReflectionClass(VouchersController::class))->newInstanceWithoutConstructor();
    $method = new ReflectionMethod($controller, '_prepEditVoucherVariables');
    $args = [&$variables];
    $method->invokeArgs($controller, $args);

    return $variables;
};

try {
    $variables = $prepEditVariables($secondSite->handle);
    check('A link from the second site’s index loads that site’s voucher', $variables['site']->id === $secondSite->id && $variables['voucher']->siteId === $secondSite->id);
    check('The page loads the site its breadcrumb names', $variables['voucher']->siteId === Cp::requestedSite()->id);

    $variables = $prepEditVariables($secondSite->handle, ['voucherId' => null]);
    check('A new voucher uses the site in the URL', $variables['voucher']->siteId === $secondSite->id);

    $variables = $prepEditVariables(null);
    check('A link without a site loads the primary site', $variables['voucher']->siteId === $primarySite->id);

    $variables = $prepEditVariables($secondSite->handle, ['site' => $secondSite]);
    check('The edit page’s own site menu still works', $variables['voucher']->siteId === $secondSite->id);
} finally {
    Craft::$app->set('request', $originalRequest);
}

echo "Done\n";
