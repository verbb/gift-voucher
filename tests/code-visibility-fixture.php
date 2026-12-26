<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
$purchasableId = (int)getenv('GIFT_VOUCHER_TEST_PURCHASABLE_ID');

if (!$craftPath || !$voucherId || !$purchasableId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT, GIFT_VOUCHER_TEST_VOUCHER_ID, and GIFT_VOUCHER_TEST_PURCHASABLE_ID for a development site.');
}

// Boot the web application, so the real controllers run with their permissions and responses.
$_SERVER = array_merge($_SERVER, ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/commerce/orders', 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => $craftPath . '/web/index.php', 'HTTP_HOST' => 'localhost', 'SERVER_NAME' => 'localhost', 'SERVER_PORT' => '80', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'fixture']);
ob_start();
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\elements\User;
use craft\helpers\Json;
use craft\web\Request;
use craft\web\Response;
use craft\web\View;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\storage\Session;

$failures = 0;

function check(string $name, bool $condition): void
{
    global $failures;
    $failures += $condition ? 0 : 1;
    fwrite(STDOUT, $name . ': ' . ($condition ? 'PASS' : 'FAIL') . "\n");
}

$plugin = GiftVoucher::$plugin;
$commerce = Commerce::getInstance();
$originalStorage = $plugin->getCodeStorage();

// Plugins choose their console controllers when PHP runs from the command line.
$commerce->controllerNamespace = 'craft\\commerce\\controllers';
$plugin->controllerNamespace = 'verbb\\giftvoucher\\controllers';

$storage = new class () extends Session {
    public array $codes = [];

    public function getCodes(Order $order): array
    {
        return $this->codes[$order->number] ?? [];
    }

    public function getCodeKeys(Order $order): array
    {
        return array_map(static fn(Code $code): string => $code->codeKey, $this->getCodes($order));
    }

    public function remove($code, Order $order): bool
    {
        $key = $code instanceof Code ? $code->codeKey : $code;
        $this->codes[$order->number] = array_values(array_filter($this->getCodes($order), static fn(Code $stored): bool => $stored->codeKey !== $key));

        return true;
    }
};
$plugin->set('codeStorage', $storage);
$transaction = $app->getDb()->beginTransaction();

try {
    $newCode = static function(float $amount) use ($app, $voucherId): Code {
        $code = new Code(['voucherId' => $voucherId, 'codeKey' => 'FIXTURE' . strtoupper(bin2hex(random_bytes(6))), 'originalAmount' => $amount, 'currentAmount' => $amount, 'enabled' => true]);

        if (!$app->getElements()->saveElement($code)) {
            throw new RuntimeException(Json::encode($code->getErrors()));
        }

        return Code::find()->id($code->id)->one();
    };
    $newOrder = static function(array $codes, bool $completed) use ($app, $commerce, $storage, $purchasableId): Order {
        $order = new Order(['number' => bin2hex(random_bytes(16)), 'storeId' => $commerce->getStores()->getPrimaryStore()->id, 'orderSiteId' => $app->getSites()->getPrimarySite()->id, 'suppressEmails' => true]);
        $order->setEmail('code-visibility@example.test');
        $storage->codes[$order->number] = $codes;
        $order->setRecalculationMode(Order::RECALCULATION_MODE_ADJUSTMENTS_ONLY);
        $order->addLineItem($commerce->getLineItems()->create($order, ['purchasableId' => $purchasableId]));

        if (!$app->getElements()->saveElement($order, false)) {
            throw new RuntimeException(Json::encode($order->getErrors()));
        }

        if ($completed) {
            // A completed order, without running the site's own completion handlers.
            craft\helpers\Db::update('{{%commerce_orders}}', ['isCompleted' => true, 'dateOrdered' => craft\helpers\Db::prepareDateForDb(new DateTime()), 'orderStatusId' => $commerce->getOrderStatuses()->getDefaultOrderStatusId()], ['id' => $order->id]);
        }

        return Order::find()->id($order->id)->status(null)->one();
    };
    $newUser = static function(array $permissions) use ($app): User {
        $user = new User(['username' => 'fixture-' . bin2hex(random_bytes(4)), 'email' => bin2hex(random_bytes(4)) . '@example.test', 'active' => true]);

        if (!$app->getElements()->saveElement($user, false) || !$app->getUserPermissions()->saveUserPermissions($user->id, $permissions)) {
            throw new RuntimeException('Unable to save the test user.');
        }

        return User::find()->id($user->id)->status(null)->one();
    };
    // Runs a control panel action as a user, and returns its response with the page scripts it registered.
    $run = static function(User $user, $module, string $route, array $params = [], array $body = [], bool $raw = false) use ($app): array {
        $request = new Request(['cookieValidationKey' => 'fixture', 'enableCsrfValidation' => false, 'isConsoleRequest' => false]);
        $request->setIsCpRequest(true);
        $request->getHeaders()->set('Accept', 'application/json');

        if ($body) {
            $request->getHeaders()->set('X-Http-Method-Override', 'POST');
            $raw ? $request->setRawBody(Json::encode($body)) : $request->setBodyParams($body);
        }

        $app->set('request', $request);
        $app->set('response', new Response());
        $app->set('view', craft\helpers\App::viewConfig());
        $app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
        $app->getUser()->setIdentity($user);
        // Craft caches the user's sites for the length of a request.
        (fn() => $this->_editableSiteIds = null)->call($app->getSites());
        // Craft before 5.7 can't clear the site it remembers, so use the primary one there.
        $requestedSite = (new ReflectionProperty(craft\helpers\Cp::class, '_requestedSite'))->getType()->allowsNull() ? null : $app->getSites()->getPrimarySite();
        Closure::bind(static fn() => craft\helpers\Cp::$_requestedSite = $requestedSite, null, craft\helpers\Cp::class)();
        $response = $module->runAction($route, $params);

        return [$response, implode("\n", array_merge(...array_values($app->getView()->js ?: [[]])))];
    };
    $stored = static fn(Order $order): array => array_map(static fn($a): array => [$a->description, $a->sourceSnapshot['id'], $a->sourceSnapshot['codeKey'], $a->sourceSnapshot['uid'], (float)$a->amount], array_values(array_filter($commerce->getOrderAdjustments()->getAllOrderAdjustmentsByOrderId($order->id), static fn($a): bool => $a->type === 'voucher')));
    $leaks = static function(string $text, Code ...$codes): bool {
        foreach ($codes as $code) {
            if (str_contains($text, $code->codeKey) || str_contains($text, $code->uid)) {
                return true;
            }
        }

        return false;
    };
    $encode = static fn(mixed $data): string => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

    $orderPermissions = ['accesscp', 'accessplugin-commerce', 'commerce-manageorders', 'commerce-editorders', ...array_map(static fn($site): string => 'editsite:' . $site->uid, $app->getSites()->getAllSites())];
    $staff = $newUser([...$orderPermissions, 'accessplugin-gift-voucher', 'giftvoucher-managevouchers']);
    $codeStaff = $newUser([...$orderPermissions, 'accessplugin-gift-voucher', 'giftvoucher-managevouchers', 'giftvoucher-managecodes']);
    $code = $newCode(5);
    $otherCode = $newCode(5);
    $masked = '••••' . substr($code->codeKey, -4);

    foreach (['Completed order' => true, 'Incomplete order' => false] as $name => $completed) {
        $order = $newOrder([$code], $completed);
        $before = $stored($order);
        check($name . ': the voucher is applied', count($before) === 1 && $before[0][2] === $code->codeKey);

        [, $script] = $run($staff, $commerce, 'orders/edit-order', ['orderId' => $order->id]);
        check($name . ': the page hides the code from staff without Manage codes', !$leaks($script, $code));
        check($name . ': the page shows the masked code', str_contains($script, $masked) || str_contains($script, trim(json_encode($masked), '"')));
        [, $script] = $run($codeStaff, $commerce, 'orders/edit-order', ['orderId' => $order->id]);
        check($name . ': the page shows the code to staff with Manage codes', str_contains($script, $code->codeKey));

        $data = ['order' => Order::find()->id($order->id)->status(null)->one()->toArray()];
        [$response] = $run($codeStaff, $commerce, 'orders/refresh', [], ['order' => ['recalculationMode' => $completed ? 'none' : 'all'] + $data['order'] + ['notices' => []]], true);
        check($name . ': a refresh shows the code to staff with Manage codes', str_contains($encode($response->data), $code->codeKey));
        [$response] = $run($staff, $commerce, 'orders/refresh', [], ['order' => ['recalculationMode' => $completed ? 'none' : 'all'] + $data['order'] + ['notices' => []]], true);
        $page = $response->data;
        check($name . ': a refresh hides the code', !$leaks($encode($page), $code) && str_contains($encode($page), $masked));

        // Save exactly what the page was given, as Commerce's order editor does.
        $run($staff, $commerce, 'orders/save', [], ['orderData' => Json::encode($page)]);
        check($name . ': saving keeps the stored code, its description and its amount', $stored($order) === $before);
        $plugin->getReservations()->reserveOrder(Order::find()->id($order->id)->status(null)->one());
        check($name . ': the saved voucher can still be reserved', true);

        if (!$completed) {
            verbb\giftvoucher\records\Reservation::deleteAll(['orderNumber' => $order->number]);
        }

        // Recalculating a completed order uses the value it holds, not code storage.
        if ($completed) {
            // Recalculating builds new adjustments, which have no ID when they're posted back.
            [$response] = $run($staff, $commerce, 'orders/refresh', [], ['order' => ['recalculationMode' => 'all'] + $page['order'] + ['notices' => []]], true);
            $recalculated = $response->data;
            check('Recalculated order: the code is hidden', !$leaks($encode($recalculated), $code) && str_contains($encode($recalculated), $masked));
            $run($staff, $commerce, 'orders/save', [], ['orderData' => Json::encode($recalculated)]);
            check('Recalculated order: saving keeps the code', array_column($stored($order), 2) === [$code->codeKey] && array_column($stored($order), 3) === [$code->uid] && str_contains($stored($order)[0][0], $code->codeKey));

            // A masked code only stands for a code this order already has.
            $forged = $recalculated;

            foreach ($forged['order']['orderAdjustments'] as &$adjustment) {
                if ($adjustment['type'] === 'voucher') {
                    $adjustment['id'] = null;
                    $adjustment['sourceSnapshot'] = ['id' => $otherCode->id, 'codeKey' => '••••' . substr($otherCode->codeKey, -4), 'uid' => null];
                }
            }

            unset($adjustment);
            $run($staff, $commerce, 'orders/save', [], ['orderData' => Json::encode($forged)]);
            check('Another code can’t be put on an order by its ID', !in_array($otherCode->codeKey, array_column($stored($order), 2), true));

            verbb\giftvoucher\records\Reservation::deleteAll(['orderNumber' => $order->number]);

            // An order whose redeemed voucher is missing gets it back from its redemption, not from its saved adjustments.
            $redeemed = $newOrder([$otherCode], true);
            $plugin->getReservations()->redeemOrder($redeemed);
            $storage->codes[$redeemed->number] = [];
            craft\helpers\Db::delete('{{%commerce_orderadjustments}}', ['orderId' => $redeemed->id]);
            [$response] = $run($staff, $commerce, 'orders/refresh', [], ['order' => ['recalculationMode' => 'all'] + Order::find()->id($redeemed->id)->status(null)->one()->toArray() + ['notices' => []]], true);
            check('Restored voucher: the code is hidden', !$leaks($encode($response->data), $otherCode) && str_contains($encode($response->data), '••••' . substr($otherCode->codeKey, -4)));
            $run($staff, $commerce, 'orders/save', [], ['orderData' => Json::encode($response->data)]);
            check('Restored voucher: saving keeps the code', array_column($stored($redeemed), 2) === [$otherCode->codeKey] && array_column($stored($redeemed), 3) === [$otherCode->uid]);

            // The adjustment's name can't fall back to the code once the voucher is deleted or purged.
            foreach (['deleted' => static fn() => craft\helpers\Db::update('{{%elements}}', ['dateDeleted' => craft\helpers\Db::prepareDateForDb(new DateTime())], ['id' => $voucherId]), 'purged' => static fn() => craft\helpers\Db::update('{{%giftvoucher_codes}}', ['voucherId' => null], ['id' => $otherCode->id])] as $state => $remove) {
                $remove();
                craft\helpers\Db::delete('{{%commerce_orderadjustments}}', ['orderId' => $redeemed->id]);
                [$response] = $run($staff, $commerce, 'orders/refresh', [], ['order' => ['recalculationMode' => 'all'] + Order::find()->id($redeemed->id)->status(null)->one()->toArray() + ['notices' => []]], true);
                check('Voucher ' . $state . ': the code is hidden', !$leaks($encode($response->data), $otherCode) && str_contains($encode($response->data), '••••' . substr($otherCode->codeKey, -4)));
                $run($staff, $commerce, 'orders/save', [], ['orderData' => Json::encode($response->data)]);
                check('Voucher ' . $state . ': saving keeps the code', array_column($stored($redeemed), 2) === [$otherCode->codeKey] && array_column($stored($redeemed), 3) === [$otherCode->uid]);
            }
            craft\helpers\Db::update('{{%elements}}', ['dateDeleted' => null], ['id' => $voucherId]);
            craft\helpers\Db::update('{{%giftvoucher_codes}}', ['voucherId' => $voucherId], ['id' => $otherCode->id]);
        }
    }

    $order = $newOrder([$code, $otherCode], false);
    [$response] = $run($staff, $plugin, 'vouchers/get-modal-body', [], ['orderId' => $order->id]);
    check('The voucher modal hides codes', !$leaks($encode($response->data), $code, $otherCode) && str_contains($encode($response->data), $masked));
    [$response] = $run($codeStaff, $plugin, 'vouchers/get-modal-body', [], ['orderId' => $order->id]);
    check('The voucher modal shows codes to staff with Manage codes', str_contains($encode($response->data), $code->codeKey));
    $unrelated = $newCode(5);
    [$response] = $run($staff, $plugin, 'order-vouchers/remove-code', [], ['orderId' => $order->id, 'codeId' => $unrelated->id]);
    check('A code that isn’t on the order can’t be removed', !$response->data['success'] && count($storage->getCodes($order)) === 2);
    [$response] = $run($staff, $plugin, 'order-vouchers/remove-code', [], ['orderId' => $order->id, 'codeId' => $code->id]);
    check('A code is removed by its ID', $response->data['success'] && $storage->getCodeKeys($order) === [$otherCode->codeKey]);
    check('The response hides the codes left on the order', !$leaks($encode($response->data), $otherCode));
    [$response] = $run($codeStaff, $plugin, 'order-vouchers/remove-code', [], ['orderId' => $order->id, 'voucherCode' => $otherCode->codeKey]);
    check('A code is still removed by its key', $response->data['success'] && $storage->getCodeKeys($order) === []);

    $order = $newOrder([$code], true);
    $export = ['elementType' => Order::class, 'context' => 'index', 'source' => '*', 'criteria' => ['id' => $order->id, 'status' => null], 'type' => craft\commerce\exports\Expanded::class, 'format' => 'json'];
    [$response] = $run($staff, $app, 'element-indexes/export', [], $export);
    check('An Expanded order export hides the code', count($response->data) === 1 && !$leaks($encode($response->data), $code) && str_contains($encode($response->data), $masked));
    [$response] = $run($codeStaff, $app, 'element-indexes/export', [], $export);
    check('An Expanded order export shows the code to staff with Manage codes', str_contains($encode($response->data), $code->codeKey));

    // Outside those screens, such as on the site or in the queue.
    $app->controller = null;
    $app->getUser()->setIdentity($staff);
    check('Site templates and emails still get the code', str_contains($encode($order->toArray()), $code->codeKey) && (new verbb\giftvoucher\variables\GiftVoucherVariable())->getVoucherCodeKey(array_values(array_filter($order->getAdjustments(), static fn($a): bool => $a->type === 'voucher'))[0]) === $code->codeKey);
} finally {
    $plugin->set('codeStorage', $originalStorage);
    $transaction->rollBack();
    ob_end_clean();
}

exit($failures ? 1 : 0);
