<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. It only validates, and writes nothing.
// The configured voucher's code field layout must have no required fields, so the line item check passes on amounts alone.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');
if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\base\Element;
use craft\commerce\models\LineItem;
use verbb\giftvoucher\elements\Voucher;
use yii\base\ModelEvent;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\controllers\CodesController;
use verbb\giftvoucher\elements\Code;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

function useFormattingLocale(string $localeId): void
{
    $locale = Craft::$app->getI18n()->getLocaleById($localeId);
    Craft::$app->set('formattingLocale', $locale);
    Craft::$app->set('formatter', $locale->getFormatter());
}

function codeWithAmounts(int $voucherId, ?float $originalAmount, ?float $currentAmount): Code
{
    return new Code([
        'voucherId' => $voucherId,
        'originalAmount' => $originalAmount,
        'currentAmount' => $currentAmount,
    ]);
}

// The controller's init() checks CP permissions, so call the amount parser without constructing it.
$controller = (new ReflectionClass(CodesController::class))->newInstanceWithoutConstructor();
$normalizeAmount = new ReflectionMethod($controller, '_normalizeAmount');
$normalize = static fn(mixed $value): mixed => $normalizeAmount->invoke($controller, $value);
$getAmountError = new ReflectionMethod($controller, '_getAmountError');
$amountError = static fn(float|false|null $amount): ?string => $getAmountError->invoke($controller, $amount);

$originalLocale = Craft::$app->getFormattingLocale();
$originalFormatter = Craft::$app->getFormatter();

try {
    useFormattingLocale('en-US');
    check('A blank amount is treated as missing', $normalize('') === null && $normalize('  ') === null && $normalize(null) === null);
    check('A plain amount is read', $normalize('25.50') === 25.5 && $normalize(' 100 ') === 100.0);
    check('A grouped amount is read in full', $normalize('1,000') === 1000.0);
    check('A negative amount is read so validation can reject it', $normalize('-5') === -5.0);
    check('A currency symbol is not a valid amount', $normalize('$50') === false);
    check('Text is not a valid amount', $normalize('fifty') === false);
    check('An amount too large to store as a number is not valid', $normalize('1e999') === false);
    check('An array is not a valid amount', $normalize(['25']) === false);

    useFormattingLocale('de-DE');
    check('A comma decimal is read in a comma-decimal locale', $normalize('25,50') === 25.5);
    check('A grouped amount is read in a comma-decimal locale', $normalize('1.000,50') === 1000.5);

    // The edit form shows amounts with the number filter, so an untouched value must save unchanged.
    $template = file_get_contents(dirname((new ReflectionClass(GiftVoucher::class))->getFileName()) . '/templates/codes/_fields.html');
    check('The edit form formats the current amount for the user\'s locale', str_contains($template, 'value: code.currentAmount | number'));
    check('The edit form formats the posted original amount for the user\'s locale', str_contains($template, 'value="{{ code.originalAmount | number }}"'));

    foreach (['en-US', 'de-DE', 'fr-FR'] as $localeId) {
        useFormattingLocale($localeId);
        foreach ([1234.5, 25.0, 0.0] as $amount) {
            $shown = Craft::$app->getView()->renderString('{{ amount | number }}', ['amount' => $amount]);
            check("A formatted amount saves unchanged in {$localeId}: {$shown}", $normalize($shown) === $amount);
        }
    }
} finally {
    Craft::$app->set('formattingLocale', $originalLocale);
    Craft::$app->set('formatter', $originalFormatter);
}

// The control panel saves in the live scenario, so the controller checks amounts itself.
check('The control panel rejects text that is not a number', $amountError(false) === 'Enter a valid amount.');
check('The control panel requires an amount', $amountError(null) === 'Amount is required.');
check('The control panel rejects a negative amount', $amountError(-5.0) === 'Enter an amount of 0 or more.');
check('The control panel accepts a fully redeemed amount', $amountError(0.0) === null);
check('The control panel accepts a positive amount', $amountError(25.5) === null);

$code = codeWithAmounts($voucherId, null, null);
check('A code without amounts fails validation instead of reaching the database', !$code->validate());
check('A missing amount reports that it is required', $code->getFirstError('currentAmount') === 'Amount is required.');

$code = codeWithAmounts($voucherId, -20, -20);
check('A negative amount fails validation', !$code->validate());
check('A negative amount reports the minimum', $code->getFirstError('currentAmount') === 'Enter an amount of 0 or more.');

$code = codeWithAmounts($voucherId, 20, 0);
check('A fully redeemed code is still valid', $code->validate());

$code = codeWithAmounts($voucherId, -20, -20);
$code->setScenario(Element::SCENARIO_ESSENTIALS);
check('Resaving an older code with a negative amount is still allowed', $code->validate());

// Adding a voucher to the cart validates a code that has no amounts yet, in the live scenario.
$voucher = Voucher::find()->id($voucherId)->status(null)->one();
$lineItem = new LineItem();
$lineItem->setPurchasable($voucher);
$event = new ModelEvent(['sender' => $lineItem]);
GiftVoucher::$plugin->getCodes()->handleValidateLineItem($event);
check('A voucher line item still validates: ' . json_encode($lineItem->getErrors()), $event->isValid && !$lineItem->hasErrors());
