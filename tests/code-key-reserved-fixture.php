<?php
// Run against a development Craft application with Commerce and Gift Voucher installed, on MySQL or PostgreSQL.
// Codes are created inside a transaction and rolled back.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');

if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\events\GenerateCodeEvent;
use yii\base\Event;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }

    echo $name . ": PASS\n";
}

// Leaving out the key generates one.
function code(?string $key = null, bool $enabled = true): Code
{
    $code = new Code([
        'voucherId' => (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID'),
        'codeKey' => $key,
        'originalAmount' => 20,
        'currentAmount' => 20,
        'enabled' => $enabled,
    ]);

    if (!Craft::$app->getElements()->saveElement($code)) {
        throw new RuntimeException(json_encode($code->getErrors()));
    }

    return $code;
}

function errorFrom(callable $callback): ?string
{
    try {
        $callback();
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    return null;
}

$db = Craft::$app->getDb();
$elements = Craft::$app->getElements();
$codes = GiftVoucher::$plugin->getCodes();
$settings = GiftVoucher::$plugin->getSettings();
$originalSettings = [$settings->codeKeyLength, $settings->codeKeyCharacters];
$suffix = strtoupper(bin2hex(random_bytes(4)));
$listener = null;
echo 'Database: ', $db->getDriverName(), "\n";

$transaction = $db->beginTransaction();

try {
    $enabled = code('ENABLED' . $suffix);
    $disabled = code('DISABLED' . $suffix, false);
    $trashed = code('TRASHED' . $suffix);
    check('The code moves to the trash', $elements->deleteElement($trashed) && Code::find()->id($trashed->id)->trashed()->exists());

    foreach (['enabled' => $enabled, 'disabled' => $disabled, 'trashed' => $trashed] as $status => $code) {
        check("The key of a code that’s $status isn’t available", !$codes->isCodeKeyUnique($code->codeKey));
        check("The key of a code that’s $status isn’t available in lower case", !$codes->isCodeKeyUnique(strtolower($code->codeKey)));
    }

    check('An unused key is available', $codes->isCodeKeyUnique('UNUSED' . $suffix));

    // Two keys are possible, and one is taken by a disabled code.
    $settings->codeKeyCharacters = '01';
    $settings->codeKeyLength = 1;

    foreach (['0', '1'] as $key) {
        if (!$codes->isCodeKeyUnique($key)) {
            throw new RuntimeException("Use a site with no code “{$key}”.");
        }
    }

    code('0', false);
    check('A generated key skips one from a disabled code', code()->codeKey === '1');
    check('Generating a key stops when none are left', str_contains((string)errorFrom(static fn() => code()), 'Unable to find an unused code key'));
    [$settings->codeKeyLength, $settings->codeKeyCharacters] = $originalSettings;

    // A listener that numbers its codes, as the events documentation allows
    $listener = static function(GenerateCodeEvent $event) use ($codes, $suffix): void {
        $number = 0;

        do {
            $key = 'CARD' . $suffix . '-' . ++$number;
        } while (!$codes->isCodeKeyUnique($key));

        $event->codeKey = $key;
    };
    Event::on(Code::class, Code::EVENT_GENERATE_CODE_KEY, $listener);
    code('CARD' . $suffix . '-1', false);
    $elements->deleteElement(code('CARD' . $suffix . '-2'));
    check('Numbered keys skip disabled and trashed codes', code()->codeKey === 'CARD' . $suffix . '-3');
    check('The next numbered key follows', code()->codeKey === 'CARD' . $suffix . '-4');
    Event::off(Code::class, Code::EVENT_GENERATE_CODE_KEY, $listener);

    // A listener that keeps trying the same key would never finish.
    $listener = static function(GenerateCodeEvent $event) use ($codes, $disabled): void {
        do {
            $key = $disabled->codeKey;
        } while (!$codes->isCodeKeyUnique($key));

        $event->codeKey = $key;
    };
    Event::on(Code::class, Code::EVENT_GENERATE_CODE_KEY, $listener);
    check('A listener that repeats a used key is stopped', str_contains((string)errorFrom(static fn() => code()), 'Unable to find an unused code key'));
    Event::off(Code::class, Code::EVENT_GENERATE_CODE_KEY, $listener);
    check('Keys can be checked again afterwards', $codes->isCodeKeyUnique('UNUSED' . $suffix) && !$codes->isCodeKeyUnique($disabled->codeKey));

    check('A key generates as usual', mb_strlen(code()->codeKey) === $originalSettings[0]);

    // Deleting a code permanently frees its key.
    check('The code deletes permanently', $elements->deleteElement($trashed, true));
    check('Its key is available again', $codes->isCodeKeyUnique($trashed->codeKey) && code($trashed->codeKey)->id !== $trashed->id);
} finally {
    $transaction->rollBack();
    [$settings->codeKeyLength, $settings->codeKeyCharacters] = $originalSettings;

    if ($listener) {
        Event::off(Code::class, Code::EVENT_GENERATE_CODE_KEY, $listener);
    }
}
