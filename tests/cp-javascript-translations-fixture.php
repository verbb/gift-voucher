<?php
// Run against a development Craft application with Gift Voucher installed.
// Checks that every message the control panel scripts pass to `Craft.t()` is sent to the browser with the plugin's assets.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
if (!$craftPath) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT for a development site.');
}
require_once $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\helpers\Json;
use craft\web\AssetManager;
use craft\web\View;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\web\assets\cp\GiftVoucherAsset;
use yii\i18n\MessageSource;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

// Collect the messages from the scripts' source and the scripts in the templates.
$messages = [];
$basePath = GiftVoucher::$plugin->getBasePath();
$files = glob($basePath . '/web/assets/cp/src/*.js');
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($basePath . '/templates', FilesystemIterator::SKIP_DOTS)) as $file) {
    $files[] = $file->getPathname();
}
foreach ($files as $file) {
    preg_match_all('/Craft\.t\(\s*([\'"])gift-voucher\1\s*,\s*([\'"])(.*?)(?<!\\\\)\2/s', file_get_contents($file), $matches);
    array_push($messages, ...array_map('stripslashes', $matches[3]));
}
$messages = array_unique($messages);
check('The scripts have messages to translate', in_array('New code', $messages) && in_array('No voucher types exist yet.', $messages));

$i18n = Craft::$app->getI18n();
$originalTranslations = $i18n->translations;
$originalLanguage = Craft::$app->language;

try {
    // Stands in for a site's own translation file, with every message translated.
    $i18n->translations['gift-voucher'] = new class(['forceTranslation' => true]) extends MessageSource {
        protected function translateMessage($category, $message, $language): string
        {
            return 'DE ' . $message;
        }
    };
    Craft::$app->language = 'de';

    // Resolve the bundle without publishing it, so nothing is written to the site's resources folder.
    $view = new View();
    $view->setAssetManager(new class(['basePath' => sys_get_temp_dir(), 'baseUrl' => '/cpresources']) extends AssetManager {
        public function getBundle($name, $publish = true)
        {
            return parent::getBundle($name, false);
        }
    });
    $bundle = new GiftVoucherAsset(['baseUrl' => '/cpresources/gift-voucher']);
    $bundle->registerAssetFiles($view);
    $js = implode("\n", $view->js[View::POS_BEGIN] ?? []);

    foreach ($messages as $message) {
        $expected = 'Craft.translations["gift-voucher"][' . Json::encode($message) . '] = ' . Json::encode('DE ' . $message);
        check('Sent to the browser: ' . $message, str_contains($js, $expected));
    }
} finally {
    $i18n->translations = $originalTranslations;
    Craft::$app->language = $originalLanguage;
}

echo "Control panel JavaScript translations fixture complete.\n";
