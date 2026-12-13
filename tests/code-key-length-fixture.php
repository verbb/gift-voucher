<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
// Read-only: settings are changed in memory only and no codes are saved.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
if (!$craftPath) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT for a development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\models\Settings;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

// Validate the way Craft saves plugin settings from the control panel: unsafe setAttributes(), then validate().
$validates = static function(mixed $codeKeyLength): bool {
    $settings = new Settings();
    $settings->setAttributes(['codeKeyLength' => $codeKeyLength], false);

    return $settings->validate(['codeKeyLength']);
};

check('The default code length is valid', (new Settings())->validate(['codeKeyLength']));
check('A positive code length is valid', $validates('12'));

foreach (['blank' => '', 'non-numeric' => 'abc', 'zero' => '0', 'negative' => '-5'] as $label => $value) {
    check('A ' . $label . ' code length is rejected', !$validates($value));
}

// Lengths below 1 can already be stored by earlier releases or set in the config file, so generation must still
// produce a usable key from them.
$plugin = GiftVoucher::$plugin;
$settings = $plugin->getSettings();
$originalLength = $settings->codeKeyLength;
$defaultLength = (new Settings())->codeKeyLength;
$alphabet = $settings->codeKeyCharacters;

try {
    foreach ([0, -5] as $length) {
        $settings->codeKeyLength = $length;
        $codeKey = $plugin->getCodes()->generateCodeKey();
        check('A stored code length of ' . $length . ' generates a key of the default length', strlen($codeKey) === $defaultLength);
        check('A stored code length of ' . $length . ' generates a key from the configured characters', strspn($codeKey, $alphabet) === strlen($codeKey));
    }

    $settings->codeKeyLength = 12;
    check('A valid code length is used as set', strlen($plugin->getCodes()->generateCodeKey()) === 12);
} finally {
    $settings->codeKeyLength = $originalLength;
}
