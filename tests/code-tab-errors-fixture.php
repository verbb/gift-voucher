<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
// Checks that the code edit page marks the tabs with an invalid field. The field layout and code are built in memory
// and nothing is saved.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
if (!$craftPath) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT for a development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\fieldlayoutelements\CustomField;
use craft\fields\PlainText;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\controllers\CodesController;
use verbb\giftvoucher\elements\Code;
use yii\web\Response;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

$layout = new FieldLayout(['type' => Code::class]);
$tabs = [];

foreach (['Recipient' => 'recipient', 'Delivery' => 'delivery'] as $name => $handle) {
    $field = new PlainText(['name' => $name, 'handle' => $handle, 'uid' => StringHelper::UUID()]);
    $tab = new FieldLayoutTab(['layout' => $layout, 'name' => $name, 'uid' => StringHelper::UUID()]);
    $tab->setElements([new CustomField($field, ['uid' => StringHelper::UUID()])]);
    $tabs[] = $tab;
}

$layout->setTabs($tabs);

// A code that uses the layout above instead of the site's own.
$newCode = static function(array $config = []) use ($layout): Code {
    $code = new class($config) extends Code {
        public static ?FieldLayout $testLayout = null;

        public function getFieldLayout(): ?FieldLayout
        {
            return self::$testLayout;
        }
    };
    $code::$testLayout = $layout;

    return $code;
};

// The real `actionEdit()`, without the permission check in `init()`, returning the variables it gives the template.
$editVariables = static function(Code $code): array {
    $controller = new class('codes', GiftVoucher::$plugin) extends CodesController {
        public array $variables = [];

        public function init(): void
        {
        }

        public function renderTemplate(string $template, array $variables = [], ?string $templateMode = null): Response
        {
            $this->variables = $variables;

            return new Response();
        }
    };
    $controller->actionEdit(null, $code);

    return $controller->variables;
};

$classes = static fn(array $variables): array => array_column($variables['tabs'], 'class', 'label');
$settings = Craft::t('app', 'Settings');

$code = $newCode();
check('No tab is marked when the code has no errors', array_filter($classes($editVariables($code))) === []);

$code->addError('recipient', 'Recipient cannot be blank.');
check('Only the tab with the invalid field is marked', array_filter($classes($editVariables($code))) === ['Recipient' => 'error']);

$code->clearErrors();
$code->addError('voucherId', 'Voucher cannot be blank.');
check('A missing voucher marks the Settings tab', array_filter($classes($editVariables($code))) === [$settings => 'error']);
