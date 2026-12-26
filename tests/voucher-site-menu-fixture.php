<?php
// Run against a development Craft application with Gift Voucher installed.
// Checks the voucher edit page's site menu links for each way Craft can build control panel URLs. Nothing is saved.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
if (!$craftPath) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT for a development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\helpers\UrlHelper;
use craft\web\Request;
use verbb\giftvoucher\web\twig\CpExtensions;

$failures = [];

// Carries on after a failure, so one run shows which setups work.
$check = static function(string $name, bool $condition) use (&$failures): void {
    if (!$condition) {
        $failures[] = $name;
    }

    echo $name . ($condition ? ": PASS\n" : ": FAIL\n");
};

$siteUrl = rtrim((string)Craft::$app->getSites()->getPrimarySite()->getBaseUrl(), '/');
if (!$siteUrl) {
    throw new RuntimeException('The primary site needs a base URL.');
}

$generalConfig = Craft::$app->getConfig()->getGeneral();
$settings = ['omitScriptNameInUrls', 'usePathInfo', 'pathParam', 'cpTrigger', 'baseCpUrl'];
$original = [];
foreach ($settings as $setting) {
    $original[$setting] = $generalConfig->$setting;
}
$originalRequest = Craft::$app->getRequest();
$originalServer = $_SERVER;

$path = 'gift-voucher/vouchers/giftCards/123';

// Before the fix, the edit page passed a finished URL instead of a path, and links were relative to the domain. Follow
// both here, so the "before" run only fails for the setup that's broken.
$takesUrl = (new ReflectionMethod(CpExtensions::class, 'giftVoucherSiteMenu'))->getParameters()[2]->getName() === 'absoluteUrl';

// The site handles don't need to exist, because each link names its own site.
$secondSiteLink = static function(array $config) use ($generalConfig, $siteUrl, $path, $takesUrl): string {
    foreach ($config + ['pathParam' => 'p', 'cpTrigger' => 'admin', 'baseCpUrl' => null] as $setting => $value) {
        $generalConfig->$setting = $value;
    }

    $parts = parse_url($generalConfig->baseCpUrl ?? $siteUrl);
    $_SERVER = array_merge($_SERVER, [
        'HTTP_HOST' => $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''),
        'SERVER_NAME' => $parts['host'],
        'SERVER_PORT' => (string)($parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80)),
        'REQUEST_URI' => rtrim($parts['path'] ?? '', '/') . '/' . UrlHelper::prependCpTrigger($path),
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

    Craft::$app->set('request', new Request(['generalConfig' => $generalConfig]));

    // Grouped the way Craft returns the menu for an install with more than one site group.
    $siteMenu = [[
        'heading' => 'Sites',
        'items' => array_map(static fn(string $handle, int $id): array => [
            'status' => null,
            'url' => UrlHelper::cpUrl($path, ['site' => $handle]),
            'attributes' => ['data' => ['site-id' => $id]],
        ], ['default', 'german'], [1, 2]),
    ]];

    $url = (new CpExtensions())->giftVoucherSiteMenu($siteMenu, [1, 2], $takesUrl ? UrlHelper::cpUrl($path) : $path)[0]['items'][1]['url'];

    return str_starts_with($url, '/') ? UrlHelper::hostInfo(UrlHelper::cpUrl($path)) . $url : $url;
};

$query = static function(string $url): array {
    parse_str((string)parse_url($url, PHP_URL_QUERY), $params);

    return $params;
};

try {
    $url = $secondSiteLink(['omitScriptNameInUrls' => false, 'usePathInfo' => false]);
    $check('Craft’s default URL settings keep the control panel path', parse_url($url, PHP_URL_PATH) === '/index.php' && $query($url) == ['p' => "admin/$path/german", 'site' => 'german']);

    $url = $secondSiteLink(['omitScriptNameInUrls' => false, 'usePathInfo' => true]);
    $check('Path info URLs end with the site handle', parse_url($url, PHP_URL_PATH) === "/index.php/admin/$path/german" && $query($url) == ['site' => 'german']);

    $url = $secondSiteLink(['omitScriptNameInUrls' => true, 'usePathInfo' => false]);
    $check('URLs without the script name end with the site handle', str_ends_with((string)parse_url($url, PHP_URL_PATH), "/admin/$path/german") && $query($url) == ['site' => 'german']);

    $url = $secondSiteLink(['omitScriptNameInUrls' => true, 'usePathInfo' => false, 'cpTrigger' => null, 'baseCpUrl' => 'https://cp.gift-voucher.test/cms']);
    $check('A control panel on its own hostname and base path keeps both', $url === "https://cp.gift-voucher.test/cms/$path/german?site=german");
} finally {
    foreach ($original as $setting => $value) {
        $generalConfig->$setting = $value;
    }
    $_SERVER = $originalServer;
    Craft::$app->set('request', $originalRequest);
}

if ($failures) {
    throw new RuntimeException('Failed: ' . implode(', ', $failures));
}

echo "Done\n";
