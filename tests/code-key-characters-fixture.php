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
$validates = static function(string $characters): bool {
    $settings = new Settings();
    $settings->setAttributes(['codeKeyCharacters' => $characters], false);

    return $settings->validate(['codeKeyCharacters']);
};

check('The default code characters are valid', (new Settings())->validate(['codeKeyCharacters']));
check('Letters with accents are valid', $validates('ABCDEFGHJKÆØÅ2345'));
check('Blank code characters are rejected', !$validates(''));

$plugin = GiftVoucher::$plugin;
$settings = $plugin->getSettings();
$originalCharacters = $settings->codeKeyCharacters;
$originalLength = $settings->codeKeyLength;
$defaultCharacters = (new Settings())->codeKeyCharacters;

try {
    $settings->codeKeyLength = 10;

    // A blank value can already be stored by earlier releases or set in the config file.
    foreach (['ÅÄÖ' => 'ÅÄÖ', 'ABCDEFGHJKÆØÅ2345' => 'ABCDEFGHJKÆØÅ2345', 'ЖЯФ' => 'ЖЯФ', '' => $defaultCharacters] as $characters => $expected) {
        $settings->codeKeyCharacters = (string)$characters;
        $label = $characters === '' ? 'blank characters' : 'characters ' . $characters;
        $valid = true;

        for ($i = 0; $i < 50; $i++) {
            $codeKey = $plugin->getCodes()->generateCodeKey();
            $keyCharacters = mb_str_split($codeKey);

            if (!mb_check_encoding($codeKey, 'UTF-8') || count($keyCharacters) !== 10 || array_diff($keyCharacters, mb_str_split($expected))) {
                $valid = false;
                echo 'Invalid key for ' . $label . ': ' . bin2hex($codeKey) . "\n";
                break;
            }
        }

        check('50 keys from ' . $label . ' are valid UTF-8, 10 characters long and use only the expected characters', $valid);
    }

    // PostgreSQL rejects invalid UTF-8 in the uniqueness query that runs before a code is saved.
    $settings->codeKeyCharacters = 'ÅÄÖ';

    try {
        $plugin->getCodes()->isCodeKeyUnique($plugin->getCodes()->generateCodeKey());
        $queried = true;
    } catch (Throwable $e) {
        echo get_class($e) . ': ' . $e->getMessage() . "\n";
        $queried = false;
    }

    check('A key from accented characters can be checked for uniqueness', $queried);
} finally {
    $settings->codeKeyCharacters = $originalCharacters;
    $settings->codeKeyLength = $originalLength;
}
