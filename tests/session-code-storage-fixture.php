<?php
// Run with PHP 8.2+ against an installed Yii vendor folder, e.g. GIFT_VOUCHER_TEST_VENDOR=/path/to/vendor php tests/session-code-storage-fixture.php
namespace {
    $vendor = getenv('GIFT_VOUCHER_TEST_VENDOR') ?: dirname(__DIR__) . '/vendor';
    require $vendor . '/yiisoft/yii2/Yii.php';
    set_error_handler(static function($severity, $message, $file, $line) {
        throw new \ErrorException($message, 0, $severity, $file, $line);
    });

    class Craft
    {
        public static mixed $app;
    }
}

namespace craft\base {
    class Component extends \yii\base\Component {}
}

namespace craft\helpers {
    // Mirrors Craft's helper: reads never start a session, writes do.
    class Session
    {
        public static bool $started = false;
        public static array $data = [];

        public static function exists(): bool { return self::$started; }
        public static function get($key, $default = null) { return self::$started ? (self::$data[$key] ?? $default) : null; }
        public static function set($key, $value): void { self::$started = true; self::$data[$key] = $value; }
    }
}

namespace craft\commerce\elements {
    class Order
    {
        public ?int $id = null;
    }
}

namespace verbb\giftvoucher\elements {
    class Code
    {
        // Disabled and deleted codes aren't found by the lookup.
        public static array $usable = ['GOOD', 'OTHER'];

        public function __construct(public string $codeKey) {}

        public static function findOne($criteria): ?self
        {
            return in_array($criteria['codeKey'] ?? null, self::$usable, true) ? new self($criteria['codeKey']) : null;
        }
    }
}

namespace {
    use craft\commerce\elements\Order;
    use craft\helpers\Session as SessionHelper;
    use verbb\giftvoucher\elements\Code;
    use verbb\giftvoucher\storage\Session;

    foreach (['helpers/CodeHelper', 'storage/CodeStorageInterface', 'storage/Session'] as $file) {
        require __DIR__ . '/../src/' . $file . '.php';
    }

    class FixtureApp
    {
        public bool $console = false;
        public bool $saveSucceeds = true;
        public array $saves = [];
        public int $nextId = 100;

        public function getRequest(): object
        {
            return new class($this->console) {
                public function __construct(private bool $console) {}
                public function getIsConsoleRequest(): bool { return $this->console; }
            };
        }

        public function getElements(): self { return $this; }
        public function getDb(): object { return new class { public function getIsPgsql(): bool { return false; } }; }

        public function saveElement($element, bool $runValidation = true): bool
        {
            $this->saves[] = $runValidation;

            if (!$this->saveSucceeds) {
                return false;
            }

            $element->id ??= $this->nextId++;

            return true;
        }
    }

    function check(string $label, bool $condition): void
    {
        if (!$condition) {
            throw new RuntimeException('Failed: ' . $label);
        }

        echo $label . ": PASS\n";
    }

    function reset_fixture(bool $session): FixtureApp
    {
        SessionHelper::$started = $session;
        SessionHelper::$data = [];

        return Craft::$app = new FixtureApp();
    }

    $storage = new Session();

    // An unsaved cart (the first add-code or auto-redeem request) gets its ID before the code is stored.
    $app = reset_fixture(true);
    $cart = new Order();
    check('Unsaved cart: add succeeds', $storage->add('GOOD', $cart));
    check('Unsaved cart: saved once without validation', $app->saves === [false] && $cart->id === 100);
    check('Unsaved cart: code is read back under the saved ID', $storage->getCodeKeys($cart) === ['GOOD']);
    check('Unsaved cart: nothing stored under an ID-less key', !array_key_exists(Session::CODE_KEY . ':', SessionHelper::$data));

    // A visitor with no session yet (following an auto-redeem link) still keeps the code.
    $app = reset_fixture(false);
    $cart = new Order();
    $cart->id = 7;
    check('No session: add succeeds', $storage->add('GOOD', $cart));
    check('No session: session started and code read back', SessionHelper::$started && $storage->getCodeKeys($cart) === ['GOOD']);
    check('Saved cart: not saved again', $app->saves === []);
    check('Saved cart: codes accumulate without duplicates', $storage->add('OTHER', $cart) && $storage->add('GOOD', $cart) && array_values($storage->getCodeKeys($cart)) === ['GOOD', 'OTHER']);

    // Failures store nothing and report false.
    $app = reset_fixture(false);
    $app->saveSucceeds = false;
    $cart = new Order();
    check('Failed cart save: add fails without starting a session', !$storage->add('GOOD', $cart) && !SessionHelper::$started && SessionHelper::$data === []);

    $app = reset_fixture(false);
    $cart = new Order();
    check('Unknown code: add fails without saving the cart', !$storage->add('MISSING', $cart) && $app->saves === [] && !SessionHelper::$started);

    $app = reset_fixture(false);
    $app->console = true;
    check('Console request: add fails without saving or starting a session', !$storage->add('GOOD', $cart) && $app->saves === [] && !SessionHelper::$started);

    // A code that was disabled or deleted while it was on the cart can still be removed.
    $app = reset_fixture(true);
    $cart = new Order();
    $cart->id = 7;
    $storage->add('GOOD', $cart);
    $storage->add('OTHER', $cart);
    Code::$usable = ['OTHER'];
    check('Disabled code: listed until it is removed', $storage->getCodeKeys($cart) === ['GOOD', 'OTHER']);
    check('Disabled code: an unknown key removes nothing', !$storage->remove('MISSING', $cart) && $storage->getCodeKeys($cart) === ['GOOD', 'OTHER']);
    check('Disabled code: remove succeeds', $storage->remove('GOOD', $cart));
    check('Disabled code: only that code is removed', array_values($storage->getCodeKeys($cart)) === ['OTHER']);
    check('Disabled code: removing it again reports false', !$storage->remove('GOOD', $cart));
    Code::$usable = ['GOOD', 'OTHER'];
    check('Enabled code: removed by element', $storage->remove(new Code('OTHER'), $cart) && $storage->getCodeKeys($cart) === []);

    // Reads, removal and clearing keep their existing no-session behaviour.
    $app = reset_fixture(false);
    $cart->id = 7;
    check('No session: reads stay empty without starting a session', $storage->getCodeKeys($cart) === [] && $storage->getCodes($cart) === [] && !SessionHelper::$started);
    check('No session: remove and setCodes do not start a session', !$storage->remove('GOOD', $cart) && !$storage->setCodes([], $cart) && !SessionHelper::$started);
}
