<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// Use a voucher whose type is enabled for more than one site, or the check for staff with another site is skipped.
// Checks that the voucher, voucher type and order names on the codes index and code edit page only link to pages the user can open.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');

if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}

// Boot the web application, as Craft's form templates use its signed-in user and response.
$_SERVER = array_merge($_SERVER, ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/gift-voucher/codes', 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => $craftPath . '/web/index.php', 'HTTP_HOST' => 'localhost', 'SERVER_NAME' => 'localhost', 'SERVER_PORT' => '80', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'fixture']);
ob_start();
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\View;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\Voucher;
use yii\log\Logger;

$failures = 0;

function check(string $name, bool $condition): void
{
    global $failures;
    $failures += $condition ? 0 : 1;
    fwrite(STDOUT, $name . ': ' . ($condition ? 'PASS' : 'FAIL') . "\n");
}

$elements = Craft::$app->getElements();
$view = Craft::$app->getView();
$generalConfig = Craft::$app->getConfig()->getGeneral();
$originalAllowAdminChanges = $generalConfig->allowAdminChanges;
$originalIdentity = Craft::$app->getUser()->getIdentity();
$originalRequest = Craft::$app->getRequest();
// The date field in the sidebar asks which browser is in use, which only a web request can answer. Nothing sent this one, so
// give it a host and script, which control panel URLs need.
$webRequest = new Request([
    'cookieValidationKey' => 'fixture',
    'enableCsrfValidation' => false,
    'isConsoleRequest' => false,
    'isCpRequest' => true,
    'hostInfo' => 'http://localhost',
    'scriptUrl' => '/index.php',
    'url' => '/admin/gift-voucher/codes',
]);
$voucher = Voucher::find()->id($voucherId)->status(null)->one();
$typePermission = 'giftvoucher-managevouchertype:' . $voucher->getType()->uid;
$sitePermission = 'editsite:' . $voucher->getSite()->uid;
$otherSiteIds = array_diff(array_keys($voucher->getType()->getSiteSettings()), [$voucher->siteId]);
$otherSite = $otherSiteIds ? Craft::$app->getSites()->getSiteById(reset($otherSiteIds)) : null;

$transaction = Craft::$app->getDb()->beginTransaction();
try {
    $code = new Code(['voucherId' => $voucherId, 'codeKey' => 'LINKS-' . bin2hex(random_bytes(6)), 'originalAmount' => 10, 'currentAmount' => 10, 'enabled' => true]);
    if (!$elements->saveElement($code)) {
        throw new RuntimeException(json_encode($code->getErrors()));
    }

    $newUser = static function(array $permissions, bool $admin = false) use ($elements): User {
        $user = new User(['username' => 'fixture-' . bin2hex(random_bytes(4)), 'email' => bin2hex(random_bytes(4)) . '@example.test', 'active' => true, 'admin' => $admin]);
        if (!$elements->saveElement($user, false) || !Craft::$app->getUserPermissions()->saveUserPermissions($user->id, $permissions)) {
            throw new RuntimeException('Unable to save the test user.');
        }

        return User::find()->id($user->id)->status(null)->one();
    };
    // Whether each name is shown, and whether it's a link, in the index columns and the code edit page's sidebar.
    $links = static function(User $user, bool $allowAdminChanges) use ($code, $view, $generalConfig, $voucher, $originalRequest, $webRequest): array {
        Craft::$app->getUser()->setIdentity($user);
        $generalConfig->allowAdminChanges = $allowAdminChanges;
        $code = Code::find()->id($code->id)->status(null)->one();
        $source = file_get_contents($view->resolveTemplate('gift-voucher/codes/_edit', View::TEMPLATE_MODE_CP));
        preg_match('/{% block details %}(.*?){% endblock %}/s', $source, $matches);
        $result = [];

        // Only use the web request while rendering, so saving the test users doesn't expect a browser.
        Craft::$app->set('request', $webRequest);
        try {
            $sidebar = $view->renderString("{% import '_includes/forms' as forms %}" . $matches[1], ['code' => $code], View::TEMPLATE_MODE_CP, true);
        } finally {
            Craft::$app->set('request', $originalRequest);
        }

        foreach (['voucher' => (string)$voucher, 'voucherType' => $voucher->getType()->name] as $attribute => $name) {
            foreach ([$code->getAttributeHtml($attribute), $sidebar] as $html) {
                check("The {$attribute} name is shown", str_contains($html, htmlspecialchars($name)));
                $path = $attribute === 'voucher' ? 'gift-voucher/vouchers/' : 'gift-voucher/voucher-types/';
                $result[$attribute][] = (bool)preg_match('/<a [^>]*href="[^"]*' . preg_quote(rawurlencode($path), '/') . '|<a [^>]*href="[^"]*' . preg_quote($path, '/') . '/', $html);
            }
        }

        return $result;
    };

    $view->setTemplateMode(View::TEMPLATE_MODE_CP);
    $admin = $newUser([], true);
    $codeStaff = $newUser(['accesscp', 'accessplugin-gift-voucher', $sitePermission, 'giftvoucher-managecodes']);
    $voucherStaff = $newUser(['accesscp', 'accessplugin-gift-voucher', $sitePermission, 'giftvoucher-managecodes', 'giftvoucher-managevouchers', $typePermission]);

    $yes = [true, true];
    $no = [false, false];
    check('Admin with admin changes on: both are links', $links($admin, true) === ['voucher' => $yes, 'voucherType' => $yes]);
    check('Admin with admin changes off: only the voucher is a link', $links($admin, false) === ['voucher' => $yes, 'voucherType' => $no]);
    check('Staff who manage vouchers and codes: only the voucher is a link', $links($voucherStaff, true) === ['voucher' => $yes, 'voucherType' => $no]);

    if ($otherSite) {
        // The edit page opens the first of the voucher type's sites that the user can edit, so the link works for them.
        $otherSiteStaff = $newUser(['accesscp', 'accessplugin-gift-voucher', 'editsite:' . $otherSite->uid, 'giftvoucher-managecodes', 'giftvoucher-managevouchers', $typePermission]);
        check('Staff who can only edit another of the voucher type’s sites: the voucher is still a link', $links($otherSiteStaff, true) === ['voucher' => $yes, 'voucherType' => $no]);
    } else {
        fwrite(STDOUT, "Staff who can only edit another site: SKIPPED, as the voucher type has one site\n");
    }

    check('Staff who only manage codes: neither is a link', $links($codeStaff, true) === ['voucher' => $no, 'voucherType' => $no]);

    // A code from one order, then used on it and held for it, is shown with that order in four places.
    $orderStaff = $newUser(['accesscp', 'accessplugin-gift-voucher', 'accessplugin-commerce', $sitePermission, 'giftvoucher-managecodes', 'commerce-manageorders']);
    $newOrderCode = static function(?string $reference) use ($elements, $voucherId): Code {
        $order = new Order(['number' => bin2hex(random_bytes(16)), 'storeId' => Commerce::getInstance()->getStores()->getPrimaryStore()->id, 'reference' => $reference]);
        $code = new Code(['voucherId' => $voucherId, 'codeKey' => 'LINKS-' . bin2hex(random_bytes(6)), 'originalAmount' => 10, 'currentAmount' => 10, 'enabled' => true]);

        if (!$elements->saveElement($order) || !($code->orderId = $order->id) || !$elements->saveElement($code)) {
            throw new RuntimeException('Unable to save the test order and code.');
        }

        $now = Db::prepareDateForDb(new DateTime());
        Db::insert('{{%giftvoucher_reservations}}', ['codeId' => $code->id, 'orderId' => $order->id, 'orderNumber' => $order->number, 'amount' => 1, 'status' => 'held', 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => StringHelper::UUID()]);
        Db::insert('{{%giftvoucher_redemptions}}', ['codeId' => $code->id, 'orderId' => $order->id, 'amount' => 1, 'dateCreated' => $now, 'dateUpdated' => $now, 'uid' => StringHelper::UUID()]);

        return $code;
    };
    // Whether the order is shown, and whether it's a link, in the index column, sidebar, Checkout Holds and Redemptions.
    $orderPlaces = static function(User $user, Code $code) use ($view, $originalRequest, $webRequest): array {
        Craft::$app->getUser()->setIdentity($user);
        $code = Code::find()->id($code->id)->status(null)->one();
        preg_match('/{% block details %}(.*?){% endblock %}/s', file_get_contents($view->resolveTemplate('gift-voucher/codes/_edit', View::TEMPLATE_MODE_CP)), $matches);
        Craft::$app->set('request', $webRequest);

        try {
            $sidebar = $view->renderString("{% import '_includes/forms' as forms %}" . $matches[1], ['code' => $code], View::TEMPLATE_MODE_CP, true);
            $fields = $view->renderTemplate('gift-voucher/codes/_fields', ['code' => $code, 'loadedAmount' => $code->currentAmount, 'voucherElementType' => Voucher::class], View::TEMPLATE_MODE_CP);
        } finally {
            Craft::$app->set('request', $originalRequest);
        }

        [, $holds] = explode('Checkout Holds</h2>', $fields);
        [$holds, $redemptions] = explode('Redemptions</h2>', $holds);

        return array_map(static function(string $html) use ($code): string {
            $order = $code->getOrder();

            if (preg_match('/<a [^>]*href="[^"]*commerce(\/|%2F)orders(\/|%2F)' . $order->id . '\b/', $html)) {
                return 'link';
            }

            return str_contains($html, htmlspecialchars((string)$order)) ? 'text' : 'missing';
        }, [$code->getAttributeHtml('orderLink'), $sidebar, $holds, $redemptions]);
    };

    $orderCodes = ['an order' => $newOrderCode('LINKS & <b>' . bin2hex(random_bytes(3)) . '</b>'), 'a cart without a reference' => $newOrderCode(null)];

    foreach ($orderCodes as $name => $orderCode) {
        check("Admin: $name is a link in all four places", $orderPlaces($admin, $orderCode) === array_fill(0, 4, 'link'));
        check("Staff who manage orders: $name is a link in all four places", $orderPlaces($orderStaff, $orderCode) === array_fill(0, 4, 'link'));
        check("Staff who only manage codes: $name is plain text in all four places", $orderPlaces($codeStaff, $orderCode) === array_fill(0, 4, 'text'));
    }

    // Checking who can open an order doesn't add a query for each row of the index.
    $db = Craft::$app->getDb();
    $db->enableProfiling = true;
    $logger = Craft::getLogger();
    $logger->flushInterval = 0;

    foreach (['Staff who manage orders' => $orderStaff, 'Staff who only manage codes' => $codeStaff] as $name => $user) {
        Craft::$app->getUser()->setIdentity($user);
        $query = Code::find()->id(array_map(static fn(Code $code): int => $code->id, array_values($orderCodes)))->status(null);
        (new ReflectionMethod(Code::class, 'prepElementQueryForTableAttribute'))->invoke(null, $query, 'orderLink');
        [$first, $second] = $query->all();
        $first->getAttributeHtml('orderLink');
        $start = count($logger->messages);
        $second->getAttributeHtml('orderLink');
        $queries = array_filter(array_slice($logger->messages, $start), static fn(array $message): bool => $message[1] === Logger::LEVEL_PROFILE_BEGIN && $message[2] === 'yii\\db\\Command::query');
        check("$name: the Order column has no query of its own for each row", !$queries);
    }
} finally {
    $transaction->rollBack();
    $generalConfig->allowAdminChanges = $originalAllowAdminChanges;
    Craft::$app->getUser()->setIdentity($originalIdentity);
    ob_end_clean();
}

exit($failures ? 1 : 0);
