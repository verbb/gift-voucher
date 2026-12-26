<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
// Renders the code edit page's fields for a code used and held on orders whose store has another currency. The orders'
// currency is changed in the database to stand in for a second store. Everything is rolled back.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}
// Boot the web application, as Craft's form templates use its signed-in user, request and response.
$_SERVER = array_merge($_SERVER, ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/gift-voucher/codes', 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => $craftPath . '/web/index.php', 'HTTP_HOST' => 'localhost', 'SERVER_NAME' => 'localhost', 'SERVER_PORT' => '80', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'fixture']);
ob_start();
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

use craft\commerce\Plugin as Commerce;
use craft\commerce\db\Table;
use craft\commerce\elements\Order;
use craft\commerce\helpers\Currency;
use craft\commerce\models\PaymentCurrency;
use craft\commerce\services\PaymentCurrencies;
use craft\web\Request;
use craft\web\View;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\records\Redemption;
use verbb\giftvoucher\records\Reservation;

$failures = 0;

function check(string $name, bool $condition): void
{
    global $failures;
    $failures += $condition ? 0 : 1;
    fwrite(STDOUT, $name . ': ' . ($condition ? 'PASS' : 'FAIL') . "\n");
}

$commerce = Commerce::getInstance();
$paymentCurrencies = $commerce->getPaymentCurrencies();
$store = $commerce->getStores()->getCurrentStore();
$currency = null;
foreach (['EUR', 'CHF', 'NZD', 'CAD'] as $iso) {
    if (!$paymentCurrencies->getPaymentCurrencyByIso($iso, $store->id)) {
        $currency = $iso;
        break;
    }
}
if (!$currency) {
    throw new RuntimeException('The store already has every currency this fixture tries.');
}

$view = Craft::$app->getView();
$originalRequest = Craft::$app->getRequest();
// Nothing sent this request, so give it a host and script, which control panel URLs need.
$webRequest = new Request([
    'cookieValidationKey' => 'fixture',
    'enableCsrfValidation' => false,
    'isConsoleRequest' => false,
    'isCpRequest' => true,
    'hostInfo' => 'http://localhost',
    'scriptUrl' => '/index.php',
    'url' => '/admin/gift-voucher/codes',
]);
$transaction = Craft::$app->getDb()->beginTransaction();
try {
    $newOrder = static function(?string $currency) use ($store): Order {
        $order = new Order(['number' => bin2hex(random_bytes(16)), 'storeId' => $store->id, 'suppressEmails' => true]);
        if (!Craft::$app->getElements()->saveElement($order, false)) {
            throw new RuntimeException('Unable to save the fixture order.');
        }
        if ($currency) {
            Craft::$app->getDb()->createCommand()->update(Table::ORDERS, ['currency' => $currency], ['id' => $order->id])->execute();
        }

        return $order;
    };
    $newCode = static function() use ($voucherId): Code {
        $code = new Code(['voucherId' => $voucherId, 'codeKey' => 'FOREIGN-CURRENCY-' . bin2hex(random_bytes(6)), 'originalAmount' => 50, 'currentAmount' => 50, 'enabled' => true]);
        if (!Craft::$app->getElements()->saveElement($code)) {
            throw new RuntimeException(json_encode($code->getErrors()));
        }

        return $code;
    };
    $redeem = static function(Code $code, Order $order, float $amount): void {
        $redemption = new Redemption();
        $redemption->codeId = $code->id;
        $redemption->orderId = $order->id;
        $redemption->amount = $amount;
        $redemption->save(false);
    };
    $hold = static function(Code $code, Order $order, float $amount): void {
        $reservation = new Reservation();
        $reservation->codeId = $code->id;
        $reservation->orderId = $order->id;
        $reservation->orderNumber = $order->number;
        $reservation->amount = $amount;
        $reservation->status = 'held';
        $reservation->save(false);
    };
    // Null when the page can't be shown.
    $render = static function(Code $code) use ($view, $originalRequest, $webRequest): ?string {
        Craft::$app->set('request', $webRequest);

        try {
            return $view->renderTemplate('gift-voucher/codes/_fields', [
                'code' => Code::find()->id($code->id)->status(null)->one(),
                'voucherElementType' => Voucher::class,
                'loadedAmount' => $code->currentAmount, // Used once the edit page checks for a balance that changed
            ], View::TEMPLATE_MODE_CP);
        } catch (Throwable $e) {
            fwrite(STDOUT, get_class($e) . ': ' . $e->getMessage() . "\n");

            return null;
        } finally {
            Craft::$app->set('request', $originalRequest);
        }
    };
    $format = static fn(float $amount, string $iso): string => htmlspecialchars(Currency::formatAsCurrency($amount, $iso), ENT_QUOTES | ENT_SUBSTITUTE);

    $redeemed = $newCode();
    $redeem($redeemed, $newOrder($currency), 21.43);
    $held = $newCode();
    $hold($held, $newOrder($currency), 12.34);
    $local = $newCode();
    $redeem($local, $newOrder(null), 11.11);

    check('A code redeemed in another currency shows the amount as it was redeemed', str_contains($render($redeemed) ?? '', $format(21.43, $currency)));
    check('A code held in another currency shows the amount as it was held', str_contains($render($held) ?? '', $format(12.34, $currency)));
    check('A code redeemed in the store’s own currency is unchanged', str_contains($render($local) ?? '', $format(11.11, $store->getCurrency()->getCode())));

    // Once the current store takes payments in that currency, its rate must not change the amounts.
    if (!$paymentCurrencies->savePaymentCurrency(new PaymentCurrency(['storeId' => $store->id, 'iso' => $currency, 'rate' => 0.5]))) {
        throw new RuntimeException('Unable to save the fixture payment currency.');
    }
    // Forget the currencies loaded before it was added.
    $commerce->set('paymentCurrencies', PaymentCurrencies::class);
    check('The redeemed amount isn’t converted at the store’s rate', str_contains($render($redeemed) ?? '', $format(21.43, $currency)));
    check('The held amount isn’t converted at the store’s rate', str_contains($render($held) ?? '', $format(12.34, $currency)));
} finally {
    $transaction->rollBack();
    ob_end_clean();
}

exit($failures ? 1 : 0);
