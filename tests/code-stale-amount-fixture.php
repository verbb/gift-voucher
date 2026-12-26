<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// Opens the code edit page, changes the balance as a redemption or returned value would, then saves the page.
// The code field layout must have no required fields, as the control panel validates them when it saves.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');

if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}

// Boot the web application, so the real controller and form run.
$_SERVER = array_merge($_SERVER, ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/gift-voucher/codes', 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => $craftPath . '/web/index.php', 'HTTP_HOST' => 'localhost', 'SERVER_NAME' => 'localhost', 'SERVER_PORT' => '80', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'fixture']);
ob_start();
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

use craft\commerce\web\twig\Extension as CommerceExtension;
use craft\db\Query;
use craft\elements\User;
use craft\web\Request;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;
use craft\web\View;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;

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
$transaction = $app->getDb()->beginTransaction();

try {
    $useLocale = static function(string $localeId) use ($app): void {
        $locale = $app->getI18n()->getLocaleById($localeId);
        $app->set('formattingLocale', $locale);
        $app->set('formatter', $locale->getFormatter());
    };
    $newCode = static function(float $amount) use ($app, $voucherId): int {
        $code = new Code(['voucherId' => $voucherId, 'codeKey' => 'STALE' . strtoupper(bin2hex(random_bytes(6))), 'originalAmount' => $amount, 'currentAmount' => $amount, 'enabled' => true]);

        if (!$app->getElements()->saveElement($code)) {
            throw new RuntimeException(json_encode($code->getErrors()));
        }

        return $code->id;
    };
    // The same relative update that redeeming a code and returning its value make.
    $changeBalance = static fn(int $id, float $change) => (fn() => $this->_updateCodeBalance($id, $change))->call($plugin->getReservations());
    $balance = static fn(int $id): float => (float)(new Query())->select('currentAmount')->from('{{%giftvoucher_codes}}')->where(['id' => $id])->scalar();

    $user = new User(['username' => 'fixture-' . bin2hex(random_bytes(4)), 'email' => bin2hex(random_bytes(4)) . '@example.test', 'active' => true]);

    if (!$app->getElements()->saveElement($user, false) || !$app->getUserPermissions()->saveUserPermissions($user->id, ['accesscp', 'accessplugin-gift-voucher', 'giftvoucher-managecodes'])) {
        throw new RuntimeException('Unable to save the test user.');
    }

    $user = User::find()->id($user->id)->status(null)->one();
    $newRequest = static function(?array $body = null) use ($app, $user): void {
        $request = new Request(['cookieValidationKey' => 'fixture', 'enableCsrfValidation' => false, 'isConsoleRequest' => false]);
        $request->setIsCpRequest(true);

        if ($body !== null) {
            $request->getHeaders()->set('X-Http-Method-Override', 'POST');
            $request->setBodyParams($body);
        }

        $app->set('request', $request);
        $app->set('response', new Response());
        $app->set('view', craft\helpers\App::viewConfig());
        // Commerce only adds its filters to the view it started with.
        $app->getView()->registerTwigExtension(new CommerceExtension());
        $app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
        $app->getUser()->setIdentity($user);
    };
    // Render the page's fields and read the inputs a browser would post, with any errors for the current amount.
    $readForm = static function(int $codeId, array $routeParams = []) use ($app, $plugin): array {
        $response = $plugin->runAction('codes/edit', ['codeId' => $codeId] + $routeParams);
        $variables = $response->getBehavior(TemplateResponseBehavior::NAME)->variables;
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?><form>' . $app->getView()->renderTemplate('gift-voucher/codes/_fields', $variables) . '</form>');
        $inputs = [];

        foreach ($document->getElementsByTagName('input') as $input) {
            if ($input->getAttribute('name') !== '' && !$input->hasAttribute('disabled')) {
                $inputs[$input->getAttribute('name')] = $input->getAttribute('value');
            }
        }

        return [array_intersect_key($inputs, array_flip(['originalAmount', 'currentAmount', 'loadedAmount'])), $variables['code']->getErrors('currentAmount')];
    };
    $open = static function(int $codeId) use ($app, $newRequest, $readForm): array {
        $newRequest();
        $app->getUrlManager()->setRouteParams([], false);

        return $readForm($codeId)[0];
    };
    // Returns null once saved, or the inputs and errors of the page shown again.
    $save = static function(int $codeId, array $inputs, array $changes = []) use ($app, $plugin, $newRequest, $readForm, $voucherId): ?array {
        $newRequest($changes + $inputs + ['codeId' => (string)$codeId, 'voucher' => [(string)$voucherId], 'enabled' => '1', 'expiryDate' => '2030-12-31 00:00:00']);
        $app->getUrlManager()->setRouteParams([], false);

        // Craft runs the page's own action again when saving returns nothing.
        return $plugin->runAction('codes/save') ? null : $readForm($codeId, $app->getUrlManager()->getRouteParams());
    };

    $useLocale('en-US');

    $id = $newCode(100);
    $page = $open($id);
    $changeBalance($id, -60);
    check('Unedited amount: the page saves', $save($id, $page) === null);
    check('Unedited amount: a redemption since the page opened is kept', $balance($id) === 40.0);
    check('Unedited amount: the other changes are saved', Code::find()->id($id)->status(null)->one()->expiryDate?->format('Y') === '2030');

    $page = $open($id);
    $changeBalance($id, 25);
    check('Returned value: a stale page saves', $save($id, $page) === null);
    check('Returned value: it stays on the code', $balance($id) === 65.0);

    // Nothing else changed the balance, so an amount staff enter is saved as entered.
    check('Raised amount: the page saves', $save($id, $open($id), ['currentAmount' => '150']) === null && $balance($id) === 150.0);
    check('Lowered amount: the page saves', $save($id, $open($id), ['currentAmount' => '0']) === null && $balance($id) === 0.0);

    $id = $newCode(100);
    $page = $open($id);
    $changeBalance($id, -60);
    $again = $save($id, $page, ['currentAmount' => '200']);
    check('Both changed: the save is refused with the new balance', $again !== null && str_contains($again[1][0] ?? '', '40') && $balance($id) === 40.0);
    check('Both changed: the page keeps the amount staff entered', ($again[0]['currentAmount'] ?? null) === '200');
    check('Both changed: saving again uses it', $again !== null && $save($id, $again[0]) === null && $balance($id) === 200.0);

    // An amount shown again after another error must not be mistaken for the stored one.
    $again = $save($id, $open($id), ['currentAmount' => '250', 'originalAmount' => 'abc']);
    check('Another error: the page keeps the amount staff entered', $again !== null && $again[0]['currentAmount'] === '250' && $balance($id) === 200.0);
    check('Another error: the amount is saved once it’s fixed', $again !== null && $save($id, $again[0], ['originalAmount' => '100']) === null && $balance($id) === 250.0);

    $page = $open($id);
    $changeBalance($id, -50);
    $again = $save($id, $page, ['originalAmount' => 'abc']);
    check('Another error: an unedited amount shows the new balance', $again !== null && $again[0]['currentAmount'] === '200');
    check('Another error: the new balance is kept', $again !== null && $save($id, $again[0], ['originalAmount' => '100']) === null && $balance($id) === 200.0);

    // Staff haven't been shown the new balance yet, so a corrected amount is still checked against it.
    $page = $open($id);
    $changeBalance($id, -50);
    $again = $save($id, $page, ['currentAmount' => 'abc']);
    $again = $again ? $save($id, $again[0], ['currentAmount' => '300']) : null;
    check('Corrected amount: staff are told about the new balance first', $again !== null && str_contains($again[1][0] ?? '', '150') && $balance($id) === 150.0);

    $useLocale('de-DE');
    $id = $newCode(1234.5);
    $page = $open($id);
    $changeBalance($id, -1000.25);
    check('Comma decimals: an unedited amount keeps the new balance', $page['currentAmount'] === '1.234,5' && $save($id, $page) === null && $balance($id) === 234.25);
    check('Comma decimals: an edited amount is saved', $save($id, $open($id), ['currentAmount' => '1.500,75']) === null && $balance($id) === 1500.75);
    $useLocale('en-US');

    // Requests that don't include the balance they were loaded with work as before.
    check('Amount on its own: it’s saved as posted', $save($id, ['originalAmount' => '100', 'currentAmount' => '75']) === null && $balance($id) === 75.0);

    // Such as a page opened before updating, which can be shown again after an error.
    foreach (['without a loaded balance' => [], 'with an unreadable loaded balance' => ['loadedAmount' => 'abc']] as $name => $loaded) {
        $id = $newCode(100);
        $again = $save($id, ['originalAmount' => '100', 'currentAmount' => '200'] + $loaded, ['voucher' => '']);
        check("Page {$name}: it’s shown again with the stored balance", $again !== null && $again[0]['currentAmount'] === '200' && ($again[0]['loadedAmount'] ?? null) === '100' && $balance($id) === 100.0);
        check("Page {$name}: the edited amount is saved once the error is fixed", $again !== null && $save($id, $again[0]) === null && $balance($id) === 200.0);
    }

    // "Save as a new code" posts the same page without its ID.
    $id = $newCode(75);
    $page = $open($id);
    $newRequest($page + ['codeId' => '', 'voucher' => [(string)$voucherId], 'enabled' => '1']);
    $changeBalance($id, -25);
    $saved = $plugin->runAction('codes/save') !== null;
    $newId = (int)(new Query())->from('{{%giftvoucher_codes}}')->max('[[id]]');
    check('Save as a new code: the new code gets the posted amount', $saved && $newId !== $id && $balance($newId) === 75.0 && $balance($id) === 50.0);
} finally {
    $transaction->rollBack();
    ob_end_clean();
}

exit($failures ? 1 : 0);
