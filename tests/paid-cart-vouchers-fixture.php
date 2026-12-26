<?php
// Run against a development Craft application with Commerce 5.1+ and Gift Voucher installed. Every change is rolled back.
// Checks that adding or removing a code in the control panel changes the discount on a cart that was paid but never completed,
// and keeps the prices the customer paid. A browser check covers the order page itself.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
$purchasableId = (int)getenv('GIFT_VOUCHER_TEST_PURCHASABLE_ID');

if (!$craftPath || !$voucherId || !$purchasableId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT, GIFT_VOUCHER_TEST_VOUCHER_ID, and GIFT_VOUCHER_TEST_PURCHASABLE_ID for a development site.');
}

// Boot the web application, so the real controller runs with its permissions and responses.
$_SERVER = array_merge($_SERVER, ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/commerce/orders', 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => $craftPath . '/web/index.php', 'HTTP_HOST' => 'localhost', 'SERVER_NAME' => 'localhost', 'SERVER_PORT' => '80', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'fixture']);
ob_start();
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

use craft\commerce\Plugin as Commerce;
use craft\commerce\controllers\OrdersController;
use craft\commerce\elements\Order;
use craft\commerce\enums\LineItemType;
use craft\commerce\gateways\Dummy;
use craft\commerce\records\Transaction as TransactionRecord;
use craft\commerce\services\OrderAdjustments;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\App;
use craft\helpers\Json;
use craft\web\Request;
use craft\web\Response;
use craft\web\View;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\adjusters\GiftVoucherAdjuster;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\storage\Session;
use yii\base\Action;
use yii\base\Event;
use yii\web\ConflictHttpException;
use yii\web\ForbiddenHttpException;

$failures = 0;

function check(string $name, bool $condition): void
{
    global $failures;
    $failures += $condition ? 0 : 1;
    fwrite(STDOUT, $name . ': ' . ($condition ? 'PASS' : 'FAIL') . "\n");
}

$plugin = GiftVoucher::$plugin;
$commerce = Commerce::getInstance();
$completesCustomItems = version_compare($commerce->getVersion(), '5.2.1', '>=');

// For the steps that complete a cart with a custom line item
function skip(string $name): void
{
    fwrite(STDOUT, $name . ": SKIPPED, as Commerce before 5.2.1 can't complete an order with a custom line item\n");
}
$originalStorage = $plugin->getCodeStorage();

// Plugins choose their console controllers when PHP runs from the command line.
$plugin->controllerNamespace = 'verbb\\giftvoucher\\controllers';

// Every request sees the same codes, as it does with order-based storage.
$storage = new class () extends Session {
    public array $keys = [];

    public function add($code, Order $order): bool
    {
        $this->keys = array_values(array_unique([...$this->keys, $code]));

        return true;
    }

    public function remove($code, Order $order): bool
    {
        $removed = in_array($code, $this->keys, true);
        $this->keys = array_values(array_diff($this->keys, [$code]));

        return $removed;
    }

    public function getCodeKeys(Order $order): array
    {
        return $this->keys;
    }

    public function getCodes(Order $order): array
    {
        return $this->keys ? Code::find()->codeKey($this->keys)->all() : [];
    }

    public function setCodes(array $codes, Order $order): bool
    {
        $this->keys = [];

        return true;
    }
};
$plugin->set('codeStorage', $storage);
$gateway = null;

foreach ($commerce->getGateways()->getAllGateways() as $candidate) {
    if ($candidate instanceof Dummy) {
        $gateway = $candidate;

        break;
    }
}

if (!$gateway) {
    throw new RuntimeException('The development site must have a Dummy gateway.');
}

// The site's own discounts, shipping and tax would change the totals checked below.
Event::on(OrderAdjustments::class, OrderAdjustments::EVENT_REGISTER_ORDER_ADJUSTERS, static function($event): void {
    $event->types = array_values(array_filter($event->types, static fn(string $type): bool => is_a($type, GiftVoucherAdjuster::class, true)));
});

$transaction = $app->getDb()->beginTransaction();

try {
    $newCode = static function(float $amount) use ($app, $voucherId): Code {
        $code = new Code(['voucherId' => $voucherId, 'codeKey' => 'PAIDCART' . strtoupper(bin2hex(random_bytes(6))), 'originalAmount' => $amount, 'currentAmount' => $amount, 'enabled' => true]);

        if (!$app->getElements()->saveElement($code)) {
            throw new RuntimeException(Json::encode($code->getErrors()));
        }

        return $code;
    };
    $load = static fn(Order $order): Order => Order::find()->id($order->id)->status(null)->one();
    // A custom line item always costs what it's given. A purchasable costs 50 more here than it does in the store.
    $newCart = static function(Code $code, ?int $purchasableId = null) use ($app, $commerce, $gateway, $storage, $load): Order {
        $storage->keys = [$code->codeKey];
        $order = new Order(['number' => bin2hex(random_bytes(16)), 'storeId' => $commerce->getStores()->getPrimaryStore()->id, 'orderSiteId' => $app->getSites()->getPrimarySite()->id, 'gatewayId' => $gateway->id, 'email' => 'paid-cart@example.test', 'suppressEmails' => true]);

        if ($purchasableId) {
            $item = $commerce->getLineItems()->create($order, ['purchasableId' => $purchasableId]);
            $item->setPrice($item->getSalePrice() + 50);
            $item->setPromotionalPrice(null);
        } else {
            $item = $commerce->getLineItems()->create($order, [
                'sku' => 'PAID-CART-FIXTURE',
                'description' => 'Paid cart fixture',
                'price' => 100,
                'promotionalPrice' => null,
                // Commerce requires both on a custom line item
                'taxCategoryId' => $commerce->getTaxCategories()->getDefaultTaxCategory()->id,
                'shippingCategoryId' => $commerce->getShippingCategories()->getDefaultShippingCategory($order->storeId)->id,
            ], LineItemType::Custom);
        }

        $order->addLineItem($item);
        $order->setRecalculationMode(Order::RECALCULATION_MODE_ADJUSTMENTS_ONLY);

        if (!$app->getElements()->saveElement($order)) {
            throw new RuntimeException(Json::encode($order->getErrors()));
        }

        return $load($order);
    };
    // The customer pays off-site and the gateway's webhook reports it. Another plugin's error can stop the order completing.
    $pay = static function(Order $order, bool $completes) use ($app, $commerce, $plugin, $load): Order {
        $plugin->getReservations()->reserveOrder($order, true);
        $payment = $commerce->getTransactions()->createTransaction($order, null, TransactionRecord::TYPE_PURCHASE);
        $payment->status = TransactionRecord::STATUS_REDIRECT;
        $commerce->getTransactions()->saveTransaction($payment);
        $child = $commerce->getTransactions()->createTransaction(null, $commerce->getTransactions()->getTransactionByHash($payment->hash));
        $child->status = TransactionRecord::STATUS_SUCCESS;
        $break = static function() use ($completes): void {
            if (!$completes) {
                throw new RuntimeException('Broken by another plugin.');
            }
        };
        Event::on(Order::class, Order::EVENT_BEFORE_COMPLETE_ORDER, $break);

        try {
            $commerce->getTransactions()->saveTransaction($child);
        } catch (RuntimeException $e) {
            if ($completes) {
                throw $e;
            }
        } finally {
            Event::off(Order::class, Order::EVENT_BEFORE_COMPLETE_ORDER, $break);
        }

        // Commerce keeps this lock until the request ends when a listener throws.
        $app->getMutex()->release('orderComplete:' . $order->id);

        return $load($order);
    };
    $user = new User(['username' => 'fixture-' . bin2hex(random_bytes(4)), 'email' => bin2hex(random_bytes(4)) . '@example.test', 'active' => true]);
    $permissions = ['accesscp', 'accessplugin-commerce', 'commerce-manageorders', 'commerce-editorders', 'accessplugin-gift-voucher', 'giftvoucher-managevouchers', 'giftvoucher-managecodes', ...array_map(static fn($site): string => 'editsite:' . $site->uid, $app->getSites()->getAllSites())];

    if (!$app->getElements()->saveElement($user, false) || !$app->getUserPermissions()->saveUserPermissions($user->id, $permissions)) {
        throw new RuntimeException('Unable to save the test user.');
    }

    $staff = User::find()->id($user->id)->status(null)->one();
    $requests = 0;
    // What the order page's Manage gift vouchers window sends. Returns whether staff are told that it worked.
    $manage = static function(string $action, Order $order, string $codeKey) use ($app, $plugin, $staff, &$requests): bool {
        // Each address can only try one code a second.
        $_SERVER['REMOTE_ADDR'] = '127.0.0.' . ++$requests;
        $request = new Request(['cookieValidationKey' => 'fixture', 'enableCsrfValidation' => false, 'isConsoleRequest' => false]);
        $request->setIsCpRequest(true);
        $request->getHeaders()->set('Accept', 'application/json');
        $request->getHeaders()->set('X-Http-Method-Override', 'POST');
        $request->setBodyParams(['orderId' => $order->id, 'voucherCode' => $codeKey]);
        $app->set('request', $request);
        $app->set('response', new Response());
        $app->set('view', App::viewConfig());
        $app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
        $app->getUser()->setIdentity($staff);

        try {
            return $plugin->runAction('order-vouchers/' . $action, [])->data['success'];
        } finally {
            $app->controller = null;
        }
    };
    // The controller Commerce runs for its order page, without the permission checks that need a signed-in session.
    $ordersController = new class('orders', $commerce) extends OrdersController {
        public function init(): void
        {
        }
    };
    $ordersController->action = new Action('save', $ordersController);
    // What Mark as completed does after it saves the cart. Returns what stopped it, if anything did.
    $staffComplete = static function(Order $order) use ($app, $load, $ordersController, $staff): ?Throwable {
        $app->controller = $ordersController;
        $app->getUser()->setIdentity($staff);

        try {
            $load($order)->markAsComplete();
        } catch (Throwable $e) {
            $app->getMutex()->release('orderComplete:' . $order->id);

            return $e;
        } finally {
            $app->controller = null;
        }

        return null;
    };
    $discount = static fn(Order $order): float => round(array_sum(array_map(static fn($adjustment): float => $adjustment->type === GiftVoucherAdjuster::ADJUSTMENT_TYPE ? -(float)$adjustment->amount : 0.0, $load($order)->getAdjustments())), 2);
    $hold = static fn(Order $order, Code $code): array|bool => (new Query())->select(['id', 'status', 'amount'])->from('{{%giftvoucher_reservations}}')->where(['orderNumber' => $order->number, 'codeId' => $code->id])->one();
    $balance = static fn(Code $code): float => (float)(new Query())->select('currentAmount')->from('{{%giftvoucher_codes}}')->where(['id' => $code->id])->scalar();

    $code = $newCode(20);
    $otherCode = $newCode(15);
    $order = $pay($newCart($code), false);
    check('Paid cart that didn’t complete: Commerce has stopped recalculating it', !$order->isCompleted && $order->getTotalPaid() === 80.0 && $order->getRecalculationMode() === Order::RECALCULATION_MODE_NONE);
    check('Code that doesn’t exist: staff get an error and the cart isn’t changed', !$manage('add-code', $order, 'PAIDCART-MISSING') && $load($order)->getRecalculationMode() === Order::RECALCULATION_MODE_NONE && $discount($order) === 20.0);
    check('Code added: staff are told it worked and the discount follows', $manage('add-code', $order, $otherCode->codeKey) && $discount($order) === 35.0 && $load($order)->getTotalPrice() === 65.0);

    if ($completesCustomItems) {
        check('Code added: the order completes and both codes are redeemed', $staffComplete($order) === null && $load($order)->isCompleted && $balance($code) === 0.0 && $balance($otherCode) === 0.0);
    } else {
        skip('Code added: the order completes and both codes are redeemed');
    }

    $code = $newCode(20);
    $order = $pay($newCart($code), false);
    check('Code removed: staff are told it worked and the discount follows', $manage('remove-code', $order, $code->codeKey) && $discount($order) === 0.0 && $load($order)->getTotalPrice() === 100.0);
    $held = $hold($order, $code);
    check('Code removed: its value stays held until staff decide', $held && $held['status'] === 'held' && (float)$held['amount'] === 20.0);
    $error = $staffComplete($order);
    check('Code removed: staff get a message with the code when they complete the order', $error instanceof ConflictHttpException && str_contains($error->getMessage(), "($code->codeKey)"));

    if ($error) {
        $plugin->getReservations()->releaseReservation((int)$held['id'], 'Released manually from the control panel.');
    }

    if ($completesCustomItems) {
        check('Code removed: once nothing is held, the order completes and the code isn’t redeemed', $staffComplete($order) === null && $load($order)->isCompleted && $load($order)->getTotalPrice() === 100.0 && $balance($code) === 20.0);
    } else {
        skip('Code removed: once nothing is held, the order completes and the code isn’t redeemed');
    }

    // The store's price changed after the customer paid.
    $code = $newCode(5);
    $otherCode = $newCode(3);
    $order = $pay($newCart($code, $purchasableId), false);
    $price = $order->getLineItems()[0]->getSalePrice();
    check('Price changed since the payment: the discount follows and the item keeps its price', $manage('add-code', $order, $otherCode->codeKey) && $discount($order) === 8.0 && $load($order)->getLineItems()[0]->getSalePrice() === $price);
    check('Price changed since the payment: the cart still only recalculates adjustments', $load($order)->getRecalculationMode() === Order::RECALCULATION_MODE_ADJUSTMENTS_ONLY);

    // This mode already applies codes, so it isn't changed.
    $code = $newCode(20);
    $otherCode = $newCode(15);
    $order = $newCart($code);
    check('Cart that only recalculates adjustments: the discount follows and the mode is kept', $manage('add-code', $order, $otherCode->codeKey) && $discount($order) === 35.0 && $load($order)->getRecalculationMode() === Order::RECALCULATION_MODE_ADJUSTMENTS_ONLY);

    if ($completesCustomItems) {
        $code = $newCode(20);
        $order = $pay($newCart($code), true);
        $storage->keys = [];
        $refused = false;

        try {
            $manage('add-code', $order, $newCode(15)->codeKey);
        } catch (ForbiddenHttpException) {
            $refused = true;
        }

        check('Completed order: it’s still refused and doesn’t change', $refused && $load($order)->isCompleted && $load($order)->getRecalculationMode() === Order::RECALCULATION_MODE_NONE && $discount($order) === 20.0);
    } else {
        skip('Completed order: it’s still refused and doesn’t change');
    }
} finally {
    $app->controller = null;
    $plugin->set('codeStorage', $originalStorage);
    $transaction->rollBack();
    ob_end_clean();
}

exit($failures ? 1 : 0);
