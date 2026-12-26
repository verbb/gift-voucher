<?php
// Standalone: stubs Craft and Commerce, so it needs only the vendor folder (GIFT_VOUCHER_TEST_VENDOR).
namespace {
    $vendor = getenv('GIFT_VOUCHER_TEST_VENDOR') ?: dirname(__DIR__) . '/vendor';
    require $vendor . '/yiisoft/yii2/Yii.php';
    set_error_handler(static function($severity, $message, $file, $line) {
        throw new \ErrorException($message, 0, $severity, $file, $line);
    });

    class Craft
    {
        public static mixed $app;
        public static function t($category, $message): string { return $message; }
    }
}

namespace craft\base {
    class Component extends \yii\base\Component {}
    class Element { public const STATUS_ENABLED = 'enabled'; }
}

namespace craft\helpers {
    class Session
    {
        public static array $data = [];
        public static function exists(): bool { return true; }
        public static function get($key, $default) { return self::$data[$key] ?? $default; }
        public static function set($key, $value): void { self::$data[$key] = $value; }
    }
}

namespace craft\commerce\elements {
    class Order
    {
        public int $id = 9;
        public ?int $storeId = 1;
        public array $errors = [];
        public ?string $couponCode = null;
        public function addErrors($errors): void { $this->errors += $errors; }
        public function hasErrors(): bool { return $this->errors !== []; }
        public function getErrors(): array { return $this->errors; }
        public function validate(): bool { return true; }
    }
}

namespace craft\commerce\controllers {
    class BaseFrontEndController
    {
        public mixed $request;
        public function init(): void {}
        protected function requirePostRequest(): void {}
        protected function asJson($data): \yii\web\Response { return new \yii\web\Response(['data' => $data, 'charset' => 'UTF-8']); }
        protected function cartArray($cart): array { return []; }
    }
}

namespace craft\commerce {
    class Plugin
    {
        public static mixed $instance;
        public static function getInstance(): mixed { return self::$instance; }
    }
}

namespace verbb\giftvoucher {
    class GiftVoucher { public static mixed $plugin; }
}

namespace verbb\giftvoucher\elements {
    class Code
    {
        public static array $records = [];
        public ?\DateTime $expiryDate = null;
        public function __construct(public int $id, public string $codeKey, public int $available = 10) {}
        public function getVoucher(): object { return (object)['siteId' => 1]; }

        // Code keys are matched exactly, as the database query does.
        public static function findOne($criteria): ?self
        {
            if (!is_array($criteria)) {
                return self::$records[$criteria] ?? null;
            }

            foreach (self::$records as $code) {
                if ($code->codeKey === (string)$criteria['codeKey']) {
                    return $code;
                }
            }

            return null;
        }

        public static function find(): object
        {
            return new class {
                private ?string $codeKey = null;
                public function codeKey($value): static { $this->codeKey = $value; return $this; }
                public function status($value): static { return $this; }
                public function exists(): bool { return Code::findOne(['codeKey' => $this->codeKey]) !== null; }
            };
        }
    }
}

namespace {
    use craft\commerce\elements\Order;
    use craft\commerce\Plugin as Commerce;
    use verbb\giftvoucher\controllers\CartController;
    use verbb\giftvoucher\elements\Code;
    use verbb\giftvoucher\GiftVoucher;
    use verbb\giftvoucher\storage\Session;

    foreach (['controllers/CartController', 'services/Codes', 'helpers/CodeHelper', 'storage/CodeStorageInterface', 'storage/Session'] as $file) {
        require __DIR__ . '/../src/' . $file . '.php';
    }

    class FixtureRequest
    {
        public function __construct(public mixed $value) {}
        public function getParam($name): mixed { return $name === 'voucherCode' ? $this->value : null; }
        public function getAcceptsJson(): bool { return true; }
        public function getIsConsoleRequest(): bool { return false; }
    }

    class FixtureApp
    {
        public Order $cart;
        public function getDb(): object { return new class { public function getIsPgsql(): bool { return false; } }; }
        public Session $storage;
        public array $couponLookups = [];
        public function getSettings(): object { return (object)['cartVariable' => 'cart']; }
        public function getSites(): self { return $this; }
        public function getCurrentSite(): object { return (object)['id' => 1]; }
        public function getCarts(): self { return $this; }
        public function getCart(): Order { return $this->cart; }
        public function getRequest(): FixtureRequest { return new FixtureRequest(null); }
        public function getElements(): self { return $this; }
        public function saveElement($element, $validate = true): bool { return true; }
        public function getCodeStorage(): Session { return $this->storage; }
        public function getCodes(): \verbb\giftvoucher\services\Codes { return new \verbb\giftvoucher\services\Codes(); }
        public function getReservations(): self { return $this; }
        public function getAvailableAmount($code, $order): int { return $code->available; }
        public function getDiscounts(): self { return $this; }
        // Store 1 is the current store. Store 2 has a coupon of its own.
        public function getDiscountByCode($code, $storeId = null): bool { $this->couponLookups[] = $code; return $code === (($storeId ?? 1) === 2 ? 'STORE2' : 'COUPON5'); }
        public function orderCouponAvailable($order, &$error): bool { return true; }
    }

    function check(string $label, bool $condition): void
    {
        if (!$condition) {
            throw new RuntimeException('Failed: ' . $label);
        }
        echo $label . ": PASS\n";
    }

    Craft::$app = Commerce::$instance = GiftVoucher::$plugin = $app = new FixtureApp();
    $app->storage = new Session();

    Code::$records = [
        1 => new Code(1, 'CODE20'),
        2 => new Code(2, ' SPACED '),
        3 => new Code(3, 'SPACED'),
        4 => new Code(4, 'EMPTY0', 0),
    ];

    $controller = new CartController();
    $controller->init();

    $add = static function(mixed $value, int $storeId = 1) use ($app, $controller): \yii\web\Response {
        $app->cart = new Order();
        $app->cart->storeId = $storeId;
        $app->couponLookups = [];
        \craft\helpers\Session::$data = [];
        $controller->request = new FixtureRequest($value);

        return $controller->actionAddCode();
    };

    check('An exact code is added', $add('CODE20')->data['success'] && $app->storage->getCodeKeys($app->cart) === ['CODE20']);

    foreach (['trailing space' => 'CODE20 ', 'leading space' => ' CODE20', 'newline' => "CODE20\n", 'tab' => "CODE20\t", 'CRLF' => "CODE20\r\n"] as $label => $value) {
        check('A code with a ' . $label . ' is added without it', $add($value)->data['success'] && $app->storage->getCodeKeys($app->cart) === ['CODE20']);
    }

    check('A code key with surrounding spaces still matches exactly', $add(' SPACED ')->data['success'] && $app->storage->getCodeKeys($app->cart) === [' SPACED ']);

    $response = $add(' UNKNOWN ');
    check('An unknown code is still rejected', !$response->data['success'] && isset($response->data['errors']['voucherCode']) && $app->storage->getCodeKeys($app->cart) === []);

    $response = $add('EMPTY0 ');
    check('A code with no amount left is still rejected after trimming', !$response->data['success'] && ($response->data['errors']['voucherCode'] ?? null) === 'Voucher code has no amount left');

    $response = $add('COUPON5 ');
    check('A coupon with surrounding whitespace is applied without it', $response->data['success'] && $app->cart->couponCode === 'COUPON5' && $app->couponLookups === ['COUPON5']);

    // In the control panel, the order can belong to a store other than the current one.
    $response = $add('STORE2', 2);
    check('A coupon from the order’s own store is applied', $response->data['success'] && $app->cart->couponCode === 'STORE2');

    $response = $add('COUPON5', 2);
    check('A coupon from another store is rejected', !$response->data['success'] && $app->cart->couponCode === null);

    // Removal
    $app->cart = new Order();
    \craft\helpers\Session::$data = [];
    $app->storage->setCodes(['CODE20', ' SPACED '], $app->cart);
    $controller->request = new FixtureRequest('CODE20 ');
    $controller->actionRemoveCode();
    check('A code is removed when the value has surrounding whitespace', array_values($app->storage->getCodeKeys($app->cart)) === [' SPACED ']);

    $app->storage->setCodes(['SPACED', ' SPACED '], $app->cart);
    $controller->request = new FixtureRequest(' SPACED ');
    $controller->actionRemoveCode();
    check('A code key with surrounding spaces is removed exactly', array_values($app->storage->getCodeKeys($app->cart)) === ['SPACED']);
}
