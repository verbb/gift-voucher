<?php
// Run against a development Craft application with Craft Pro, Commerce and Gift Voucher installed. Every change is rolled back.
// Checks who can open the Voucher Types page, with admin changes on and off. Craft before 5.6 couldn't show it at all.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');

if (!$craftPath) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT for a development site.');
}

// Boot the web application, so the page renders with a real controller, request and signed-in user.
$_SERVER = array_merge($_SERVER, ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/gift-voucher/vouchers', 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => $craftPath . '/web/index.php', 'HTTP_HOST' => 'localhost', 'SERVER_NAME' => 'localhost', 'SERVER_PORT' => '80', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'fixture']);
ob_start();
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

use craft\elements\User;
use craft\helpers\App;
use craft\web\Controller;
use craft\web\Request;
use craft\web\Response;
use craft\web\View;
use verbb\giftvoucher\GiftVoucher;
use yii\web\ForbiddenHttpException;

$failures = 0;

function check(string $name, bool $condition): void
{
    global $failures;
    $failures += $condition ? 0 : 1;
    fwrite(STDOUT, $name . ': ' . ($condition ? 'PASS' : 'FAIL') . "\n");
}

$generalConfig = $app->getConfig()->getGeneral();
$voucherTypes = GiftVoucher::$plugin->getVoucherTypes()->getAllVoucherTypes();

if (!$voucherTypes) {
    throw new RuntimeException('The development site must have a voucher type.');
}

$transaction = $app->getDb()->beginTransaction();

try {
    $newUser = static function(array $permissions, bool $admin = false) use ($app): User {
        $user = new User(['username' => 'fixture-' . bin2hex(random_bytes(4)), 'email' => bin2hex(random_bytes(4)) . '@example.test', 'active' => true, 'admin' => $admin]);

        if (!$app->getElements()->saveElement($user, false) || !$app->getUserPermissions()->saveUserPermissions($user->id, $permissions)) {
            throw new RuntimeException('Unable to save the test user.');
        }

        return User::find()->id($user->id)->status(null)->one();
    };
    // The page as a user sees it, or null when they're refused.
    $page = static function(User $user, bool $allowAdminChanges) use ($app, $generalConfig): ?string {
        $request = new Request(['cookieValidationKey' => 'fixture', 'enableCsrfValidation' => false, 'isConsoleRequest' => false]);
        $request->setIsCpRequest(true);
        $app->set('request', $request);
        $app->set('response', new Response());
        $app->set('view', App::viewConfig());
        $app->getUser()->setIdentity($user);
        $app->controller = new class('fixture', $app) extends Controller {
        };
        $generalConfig->allowAdminChanges = $allowAdminChanges;

        try {
            return $app->getView()->renderPageTemplate('gift-voucher/voucher-types/index', [], View::TEMPLATE_MODE_CP);
        } catch (Throwable $e) {
            // Twig wraps the exception, and Craft unwraps it again to show the error page.
            if ($e instanceof ForbiddenHttpException || $e->getPrevious() instanceof ForbiddenHttpException) {
                return null;
            }

            throw $e;
        } finally {
            $app->controller = null;
        }
    };
    $listed = static fn(?string $html): bool => $html !== null && !array_filter($voucherTypes, static fn($type): bool => !str_contains($html, '"handle":"' . $type->handle . '"'));

    $admin = $newUser([], true);
    $staff = $newUser(['accesscp', 'accessplugin-gift-voucher', 'giftvoucher-managevouchers', 'giftvoucher-managecodes']);

    $html = $page($admin, true);
    check('Admin with admin changes on: every voucher type is listed', $listed($html));
    check('Admin with admin changes on: voucher types can be added, edited and deleted', str_contains((string)$html, 'voucher-types/new') && str_contains((string)$html, '"_showDelete":true') && !str_contains((string)$html, '"url":""'));

    $html = $page($admin, false);
    check('Admin with admin changes off: every voucher type is still listed', $listed($html));
    check('Admin with admin changes off: voucher types can’t be added, edited or deleted', $html !== null && !str_contains($html, 'voucher-types/new') && !str_contains($html, '"_showDelete":true') && substr_count($html, '"url":""') === count($voucherTypes));

    check('Staff who aren’t admins are refused', $page($staff, true) === null && $page($staff, false) === null);
} finally {
    $transaction->rollBack();
    ob_end_clean();
}

exit($failures ? 1 : 0);
