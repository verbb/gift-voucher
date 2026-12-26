<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// Checks that a new code has the default expiry date it was saved with, and keeps it when saved again.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');

if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\db\Query;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use yii\base\Event;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }

    echo $name . ": PASS\n";
}

$elements = Craft::$app->getElements();
$settings = GiftVoucher::$plugin->getSettings();
$originalExpiry = $settings->expiry;
$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $newCode = static fn(?DateTime $expiryDate = null): Code => new Code([
        'voucherId' => $voucherId,
        'originalAmount' => 50,
        'currentAmount' => 50,
        'expiryDate' => $expiryDate,
        'enabled' => true,
    ]);
    $stored = static fn(Code $code): ?string => (new Query())->select('expiryDate')->from('{{%giftvoucher_codes}}')->where(['id' => $code->id])->scalar() ?: null;
    $loaded = static fn(Code $code): ?int => Code::find()->id($code->id)->status(null)->one()->expiryDate?->getTimestamp();

    $settings->expiry = 12;
    $seen = null;
    $listener = static function($event) use (&$seen): void {
        $seen = $event->sender->expiryDate;
    };
    Event::on(Code::class, Code::EVENT_AFTER_SAVE, $listener);
    $code = $newCode();
    check('The code saves', $elements->saveElement($code));
    Event::off(Code::class, Code::EVENT_AFTER_SAVE, $listener);
    $storedDate = $stored($code);
    check('A default expiry date is stored', $storedDate !== null);
    check('The saved code has the stored expiry date', $code->expiryDate?->getTimestamp() === $loaded($code));
    check('After save listeners get the expiry date', $seen?->getTimestamp() === $loaded($code));
    check('Saving the code again keeps the expiry date', $elements->saveElement($code) && $stored($code) === $storedDate);

    // Staff can still clear the date, and only new codes get the default.
    $code->expiryDate = null;
    check('The expiry date can still be removed', $elements->saveElement($code) && $stored($code) === null);

    $date = new DateTime('2035-06-01 00:00:00');
    $code = $newCode($date);
    check('A date set on a new code is kept', $elements->saveElement($code) && $loaded($code) === $date->getTimestamp());

    $settings->expiry = 0;
    $code = $newCode();
    check('Without the setting, a new code doesn’t expire', $elements->saveElement($code) && $code->expiryDate === null && $stored($code) === null);
} finally {
    $settings->expiry = $originalExpiry;
    $transaction->rollBack();
}
