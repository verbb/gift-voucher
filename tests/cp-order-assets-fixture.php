<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
// Checks that the control panel order screens load the Gift Voucher assets (which add the "Manage gift vouchers"
// order action) whether the control panel uses a `cpTrigger` or its own hostname without one.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
if (!$craftPath) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT for a development site.');
}
require_once $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\web\AssetManager;
use craft\web\Request;
use craft\web\View;
use verbb\giftvoucher\web\assets\cp\GiftVoucherAsset;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

$siteUrl = rtrim((string)Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), '/');
if (!$siteUrl) {
    throw new RuntimeException('The primary site needs a base URL.');
}

$originalRequest = Craft::$app->getRequest();
$originalServer = $_SERVER;
$originalGet = $_GET;

// Render the end of a page for a simulated web request, and report whether the Gift Voucher CP assets were registered.
$registersAssets = static function(string $url, ?string $cpTrigger, ?string $baseCpUrl): bool {
    $parts = parse_url($url);
    $port = $parts['port'] ?? null;
    $_GET = [];
    $_SERVER = array_merge($_SERVER, [
        'HTTP_HOST' => $parts['host'] . ($port ? ':' . $port : ''),
        'SERVER_NAME' => $parts['host'],
        'SERVER_PORT' => (string)($port ?? ($parts['scheme'] === 'https' ? 443 : 80)),
        'REQUEST_URI' => $parts['path'],
        'QUERY_STRING' => '',
        'SCRIPT_NAME' => '/index.php',
        'PHP_SELF' => '/index.php',
        'SCRIPT_FILENAME' => CRAFT_BASE_PATH . '/web/index.php',
        'REQUEST_METHOD' => 'GET',
    ]);

    if ($parts['scheme'] === 'https') {
        $_SERVER['HTTPS'] = 'on';
    } else {
        unset($_SERVER['HTTPS']);
    }

    $generalConfig = clone Craft::$app->getConfig()->getGeneral();
    $generalConfig->cpTrigger = $cpTrigger;
    $generalConfig->baseCpUrl = $baseCpUrl;
    Craft::$app->set('request', new Request(['generalConfig' => $generalConfig]));

    // Resolve bundles without publishing them, so nothing is written to the site's resources folder.
    $view = new View();
    $view->setAssetManager(new class(['basePath' => sys_get_temp_dir(), 'baseUrl' => '/cpresources']) extends AssetManager {
        public function getBundle($name, $publish = true)
        {
            return parent::getBundle($name, false);
        }
    });
    $view->trigger(View::EVENT_END_BODY);

    return isset($view->assetBundles[GiftVoucherAsset::class]);
};

try {
    check('Orders are matched with the default cpTrigger', $registersAssets($siteUrl . '/admin/commerce/orders/1', 'admin', null));
    check('The order index is matched with the default cpTrigger', $registersAssets($siteUrl . '/admin/commerce/orders', 'admin', null));
    check('Orders are matched on a control panel hostname without a cpTrigger', $registersAssets('https://cp.gift-voucher.test/commerce/orders/1', null, 'https://cp.gift-voucher.test'));
    check('Orders are matched on a control panel base path without a cpTrigger', $registersAssets('https://cp.gift-voucher.test/cms/commerce/orders/1', null, 'https://cp.gift-voucher.test/cms'));
    check('Other control panel pages are not matched', !$registersAssets('https://cp.gift-voucher.test/commerce/products', null, 'https://cp.gift-voucher.test'));
    check('Front-end requests are not matched', !$registersAssets($siteUrl . '/commerce/orders/1', 'admin', null));
} finally {
    $_SERVER = $originalServer;
    $_GET = $originalGet;
    Craft::$app->set('request', $originalRequest);
}

echo "Done\n";
