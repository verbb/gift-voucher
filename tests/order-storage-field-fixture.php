<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// GIFT_VOUCHER_TEST_FIELD is the handle of an existing Gift Voucher Code field, which is added to the order field layout
// and used for order-based code storage.
// Checks that staff can change a cart's codes with that field on Commerce's order page, and that a completed order keeps
// the vouchers it redeemed.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
$purchasableId = (int)getenv('GIFT_VOUCHER_TEST_PURCHASABLE_ID');
$fieldHandle = getenv('GIFT_VOUCHER_TEST_FIELD');

if (!$craftPath || !$voucherId || !$purchasableId || !$fieldHandle) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT, GIFT_VOUCHER_TEST_VOUCHER_ID, GIFT_VOUCHER_TEST_PURCHASABLE_ID, and GIFT_VOUCHER_TEST_FIELD for a development site.');
}

// Boot the web application, so Commerce's order page saves with its real permissions.
$_SERVER = array_merge($_SERVER, ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/commerce/orders', 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => $craftPath . '/web/index.php', 'HTTP_HOST' => 'localhost', 'SERVER_NAME' => 'localhost', 'SERVER_PORT' => '80', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'fixture']);
ob_start();
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\commerce\queue\jobs\SendEmail;
use craft\db\Query;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\helpers\App;
use craft\helpers\Cp;
use craft\helpers\Json;
use craft\models\FieldLayoutTab;
use craft\web\Request;
use craft\web\Response;
use craft\web\View;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\fields\Codes;
use verbb\giftvoucher\storage\Order as OrderStorage;
use yii\base\Event;
use yii\mail\BaseMailer;
use yii\mail\MailEvent;
use yii\queue\PushEvent;
use yii\queue\Queue;

$failures = 0;

function check(string $name, bool $condition): void
{
    global $failures;
    $failures += $condition ? 0 : 1;
    fwrite(STDOUT, $name . ': ' . ($condition ? 'PASS' : 'FAIL') . "\n");
}

$plugin = GiftVoucher::$plugin;
$commerce = Commerce::getInstance();
$fields = $app->getFields();
$originalStorage = $plugin->getCodeStorage();

if (!$fields->getFieldByHandle($fieldHandle) instanceof Codes) {
    throw new RuntimeException("No Gift Voucher Code field with the handle “{$fieldHandle}”.");
}

// Plugins choose their console controllers when PHP runs from the command line.
$commerce->controllerNamespace = 'craft\\commerce\\controllers';
$storage = new OrderStorage(['fieldHandle' => $fieldHandle]);
$plugin->set('codeStorage', $storage);

// Completing an order can queue its status emails, and a queue outside the database isn't rolled back. Nothing is queued or
// sent from here, whatever the site's own handlers do.
$orderEmails = 0;
Event::on(Queue::class, Queue::EVENT_BEFORE_PUSH, static function(PushEvent $event) use (&$orderEmails): void {
    $orderEmails += $event->job instanceof SendEmail ? 1 : 0;
    $event->handled = true;
}, append: false);
Event::on(BaseMailer::class, BaseMailer::EVENT_BEFORE_SEND, static function(MailEvent $event): void {
    $event->isValid = false;
});

// The layout change, orders and codes are database writes inside one rollback, so project config never sees them.
$transaction = $app->getDb()->beginTransaction();

try {
    $layout = $fields->getLayoutByType(Order::class);

    if (!$layout->getFieldByHandle($fieldHandle)) {
        $tab = new FieldLayoutTab(['name' => 'Fixture', 'layout' => $layout]);
        $tab->setElements([new CustomField($fields->getFieldByHandle($fieldHandle))]);
        $layout->setTabs(array_merge($layout->getTabs(), [$tab]));

        if (!$fields->saveLayout($layout, false)) {
            throw new RuntimeException('Could not save the order field layout.');
        }
    }

    $newCode = static function(array $config = []) use ($app, $voucherId): Code {
        $code = new Code(['voucherId' => $voucherId, 'codeKey' => 'FIXTURE' . strtoupper(bin2hex(random_bytes(6))), 'originalAmount' => 1, 'currentAmount' => 1, 'enabled' => true, ...$config]);

        if (!$app->getElements()->saveElement($code)) {
            throw new RuntimeException(Json::encode($code->getErrors()));
        }

        return $code;
    };
    $load = static fn(Order $order): Order => Order::find()->id($order->id)->status(null)->one();
    $newCart = static function(array $codes) use ($app, $commerce, $storage, $purchasableId, $load): Order {
        $order = new Order(['number' => bin2hex(random_bytes(16)), 'storeId' => $commerce->getStores()->getPrimaryStore()->id, 'orderSiteId' => $app->getSites()->getPrimarySite()->id, 'suppressEmails' => true]);
        $order->setEmail('order-storage-field@example.test');
        $order->addLineItem($commerce->getLineItems()->create($order, ['purchasableId' => $purchasableId]));

        if (!$app->getElements()->saveElement($order, false) || !$storage->setCodes($codes, $order)) {
            throw new RuntimeException(Json::encode($order->getErrors()));
        }

        return $load($order);
    };
    $newUser = static function(array $permissions) use ($app): User {
        $user = new User(['username' => 'fixture-' . bin2hex(random_bytes(4)), 'email' => bin2hex(random_bytes(4)) . '@example.test', 'active' => true]);

        if (!$app->getElements()->saveElement($user, false) || !$app->getUserPermissions()->saveUserPermissions($user->id, $permissions)) {
            throw new RuntimeException('Unable to save the test user.');
        }

        return User::find()->id($user->id)->status(null)->one();
    };
    $request = static function(User $user, bool $isCpRequest, array $body, bool $raw = false) use ($app): void {
        $request = new Request(['cookieValidationKey' => 'fixture', 'enableCsrfValidation' => false, 'isConsoleRequest' => false]);
        $request->setIsCpRequest($isCpRequest);
        $request->getHeaders()->set('Accept', 'application/json');
        $request->getHeaders()->set('X-Http-Method-Override', 'POST');
        $raw ? $request->setRawBody(Json::encode($body)) : $request->setBodyParams($body);
        $app->set('request', $request);
        $app->set('response', new Response());
        $app->set('view', App::viewConfig());
        $app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
        $app->getUser()->setIdentity($user);
        // Craft caches the user's sites for the length of a request.
        (fn() => $this->_editableSiteIds = null)->call($app->getSites());
        Closure::bind(static fn() => Cp::$_requestedSite = null, null, Cp::class)();
    };
    $ids = static fn(array $codes): array => array_map(static fn(Code $code): int => $code->id, $codes);
    // Refreshes and then saves an order, as its page does, with these codes in the field. The page was opened just before,
    // unless `opened` has the codes it had then. Refreshing a completed order in the `all` mode is what "Recalculate order"
    // does.
    $save = static function(User $user, Order $order, array $codes, array $attributes = [], bool $recalculate = false, ?array $opened = null) use ($request, $commerce, $fieldHandle, $load, $ids): Order {
        $order = $load($order);
        $openedIds = $opened === null ? $order->getFieldValue($fieldHandle)->status(null)->ids() : $ids($opened);
        // Commerce leaves custom fields out of this data, as they're posted separately. Commerce 5.1 needs the notices.
        $data = ['notices' => []] + $order->toArray(array_values(array_diff(array_keys($order->fields()), [$fieldHandle])));
        $request($user, true, ['order' => ['recalculationMode' => $order->isCompleted && !$recalculate ? 'none' : 'all'] + $data], true);
        $page = $commerce->runAction('orders/refresh')->data;
        // This isn't stored on the order, so it has to be posted each time.
        $page['order'] = ['suppressEmails' => true] + $attributes + $page['order'];
        $request($user, true, [
            'orderData' => Json::encode($page),
            'fields' => [$fieldHandle => [...$ids($codes), 'savedCodeIds' => implode(',', $openedIds)]],
        ]);
        $commerce->runAction('orders/save');

        return $load($order);
    };
    $stored = static fn(Order $order): array => array_map(static fn(Code $code): string => $code->codeKey, $order->getFieldValue($fieldHandle)->status(null)->all());
    $applied = static fn(Order $order): array => array_values(array_map(static fn($a): string => $a->sourceSnapshot['codeKey'], array_filter($order->getAdjustments(), static fn($a): bool => $a->type === 'voucher')));
    $has = static function(Order $order, Code ...$codes) use ($stored, $applied): bool {
        $keys = array_map(static fn(Code $code): string => $code->codeKey, $codes);

        return $stored($order) === $keys && $applied($order) === $keys;
    };
    $balance = static fn(Code $code): float => (float)(new Query())->select('currentAmount')->from('{{%giftvoucher_codes}}')->where(['id' => $code->id])->scalar();
    $redeemed = static fn(Order $order): float => (float)(new Query())->from('{{%giftvoucher_redemptions}}')->where(['orderId' => $order->id])->sum('amount');

    $orderPermissions = ['accesscp', 'accessplugin-commerce', 'commerce-manageorders', 'commerce-editorders', ...array_map(static fn($site): string => 'editsite:' . $site->uid, $app->getSites()->getAllSites())];
    $staff = $newUser([...$orderPermissions, 'accessplugin-gift-voucher', 'giftvoucher-managevouchers']);
    $codeStaff = $newUser([...$orderPermissions, 'accessplugin-gift-voucher', 'giftvoucher-managevouchers', 'giftvoucher-managecodes']);
    $codeA = $newCode();
    $codeB = $newCode();

    $cart = $newCart([$codeA]);
    check('Cart: the code a customer added is applied', $has($cart, $codeA));
    check('Cart: saving the field unchanged keeps the code', $has($save($codeStaff, $cart, [$codeA]), $codeA));
    check('Cart: staff can add a code', $has($save($codeStaff, $cart, [$codeA, $codeB]), $codeA, $codeB));
    check('Cart: staff can remove a code', $has($save($codeStaff, $cart, [$codeB]), $codeB));
    check('Cart: staff can remove every code', $has($save($codeStaff, $cart, [])));

    $cart = $newCart([$codeA]);
    check('Cart: changes from staff without Manage codes are ignored', $has($save($staff, $cart, []), $codeA) && $has($save($staff, $cart, [$codeB]), $codeA));

    // The field posts the codes that are saved, even while it shows others after a save that failed.
    $unsaved = $load($cart);
    $unsaved->setFieldValue($fieldHandle, [$codeB->id]);
    $request($codeStaff, true, []);
    $html = $unsaved->getFieldLayout()->getFieldByHandle($fieldHandle)->getInputHtml($unsaved->getFieldValue($fieldHandle), $unsaved);
    check('Cart: the field’s input includes the saved codes', str_contains($html, 'name="' . $fieldHandle . '[savedCodeIds]" value="' . $codeA->id . '"'));

    // "Manage gift vouchers" and the customer can both change the codes while the order page is open.
    $cart = $newCart([$codeA]);
    $storage->remove($codeA, $load($cart));
    check('Page open: a code removed elsewhere stays removed', $has($save($codeStaff, $cart, [$codeA], opened: [$codeA])));
    $storage->add($codeB, $load($cart));
    check('Page open: a code added elsewhere stays', $has($save($codeStaff, $cart, [], opened: []), $codeB));
    check('Page open: a change in the field is added to one made elsewhere', $has($save($codeStaff, $cart, [$codeA], opened: []), $codeB, $codeA));

    $cart = $newCart([$codeA]);
    $storage->remove($codeA, $load($cart));
    $order = $save($codeStaff, $cart, [$codeA], ['isCompleted' => true], opened: [$codeA]);
    check('Page open: marking the cart as completed doesn’t redeem a removed code', $order->isCompleted && $applied($order) === [] && $balance($codeA) === 1.0 && $redeemed($order) === 0.0);

    $cart = $newCart([$codeA]);

    // The same staff member, on the site rather than in the control panel.
    $request($codeStaff, false, ['fields' => [$fieldHandle => [$codeB->id]]]);
    $posted = $load($cart);
    $posted->setFieldValuesFromRequest('fields');
    check('Cart: a storefront request can’t change the codes', $stored($posted) === [$codeA->codeKey]);

    // A code that can't be used stays in the field without a discount.
    $expired = $newCode(['expiryDate' => new DateTime('-2 days')]);
    $cart = $save($codeStaff, $cart, [$codeA, $expired]);
    check('Cart: an expired code is stored without a discount', $stored($cart) === [$codeA->codeKey, $expired->codeKey] && $applied($cart) === [$codeA->codeKey]);

    // Marking a cart as completed uses the codes saved with it.
    $order = $save($codeStaff, $newCart([$codeA]), [$codeB], ['isCompleted' => true]);
    check('Marked as completed: only the new code is redeemed', $order->isCompleted && $applied($order) === [$codeB->codeKey] && $balance($codeA) === 1.0 && $balance($codeB) === 0.0 && $redeemed($order) === 1.0);
    check('Marked as completed: the field is emptied', $stored($order) === []);

    // A completed order keeps what it redeemed, whatever is posted for the field.
    $ledger = static fn(Order $order): array => [$applied($order), $balance($codeA), $balance($codeB), $redeemed($order)];
    $expected = [[$codeB->codeKey], 1.0, 0.0, 1.0];

    foreach (['the redeemed code' => $codeB, 'another code' => $codeA] as $label => $code) {
        $order = $save($codeStaff, $order, [$code]);
        check("Completed order: $label isn’t added to the field", $stored($order) === [] && $ledger($order) === $expected);
        $order = $save($codeStaff, $order, [$code], [], true);
        check("Completed order: recalculating with $label posted changes nothing", $stored($order) === [] && $ledger($order) === $expected);
    }

    // A page opened before the order completed posts it as a cart. Older versions of Commerce save that, so only the
    // field is checked here.
    $request($codeStaff, true, ['fields' => [$fieldHandle => [$codeA->id]]]);
    $stale = $load($order);
    $stale->isCompleted = false;
    $stale->setFieldValuesFromRequest('fields');
    check('Completed order: a page opened before it completed can’t add a code', $stored($stale) === []);
    check('No order emails were queued', $orderEmails === 0);
} finally {
    $plugin->set('codeStorage', $originalStorage);
    $transaction->rollBack();
    ob_end_clean();
}

exit($failures ? 1 : 0);
