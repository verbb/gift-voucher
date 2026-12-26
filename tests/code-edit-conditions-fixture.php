<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
// Checks that the code edit page leaves out the fields a save ignores because of the code's voucher. The field layout
// and codes are built in memory and nothing is saved.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');

if (!$craftPath) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\base\ElementInterface;
use craft\base\conditions\ConditionRuleInterface;
use craft\elements\conditions\ElementCondition;
use craft\fieldlayoutelements\CustomField;
use craft\fields\conditions\TextFieldConditionRule;
use craft\fields\PlainText;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\controllers\CodesController;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\conditions\Voucher as VoucherConditionRule;
use yii\base\Event;
use yii\web\Response;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }

    echo $name . ": PASS\n";
}

// IDs are arbitrary, because matching a condition doesn't load the voucher.
$voucherId = 900001;
$otherVoucherId = 900002;
$codeId = 900003;

$condition = static function() use ($voucherId) {
    $condition = Code::createCondition();
    $condition->addConditionRule($condition->createConditionRule([
        'class' => VoucherConditionRule::class,
        // `elementIds` needs Craft 5.6, and later versions still accept this
        'elementId' => $voucherId,
    ]));

    return $condition;
};

// Stands in for a rule about another field on the code. By default, its value doesn't match yet.
$fieldValueCondition = static function(array $rules = [], bool $matches = false): ElementCondition {
    $condition = new class (Code::class) extends ElementCondition {
        protected function validateConditionRule(ConditionRuleInterface $rule): bool
        {
            return true;
        }
    };
    $fieldRule = new class () extends TextFieldConditionRule {
        public bool $matches = false;

        public function matchElement(ElementInterface $element): bool
        {
            return $this->matches;
        }
    };
    $fieldRule->matches = $matches;
    $condition->addConditionRule($fieldRule);

    foreach ($rules as $rule) {
        $condition->addConditionRule($rule);
    }

    return $condition;
};

$layout = new FieldLayout(['type' => Code::class]);

$tab = static function(string $name, array $fields, mixed $tabCondition = null) use ($layout): FieldLayoutTab {
    $elements = [];

    foreach ($fields as $handle => $fieldCondition) {
        $field = new PlainText(['name' => $handle, 'handle' => $handle, 'uid' => StringHelper::UUID()]);
        $element = new CustomField($field, ['uid' => StringHelper::UUID()]);
        $element->setElementCondition($fieldCondition);
        $elements[] = $element;
    }

    $tab = new FieldLayoutTab(['layout' => $layout, 'name' => $name, 'uid' => StringHelper::UUID()]);
    $tab->setElementCondition($tabCondition);
    $tab->setElements($elements);

    return $tab;
};

$layout->setTabs([
    $tab('Mixed', ['always' => null, 'limited' => $condition()]),
    $tab('Limited Fields', ['onlyField' => $condition()]),
    $tab('Limited Tab', ['tabField' => null], $condition()),
    $tab('Field Values', [
        'byValue' => $fieldValueCondition(),
        'byValueLimited' => $fieldValueCondition($condition()->getConditionRules()),
    ]),
]);

// A code that uses the layout above instead of the site's own.
$newCode = static function(array $config = []) use ($layout): Code {
    $code = new class ($config) extends Code {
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
    $controller = new class ('codes', GiftVoucher::$plugin) extends CodesController {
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

$tabLabels = static fn(array $variables): array => array_values(array_column($variables['tabs'], 'label'));

$fieldHandles = static function(array $variables): array {
    $handles = [];

    foreach ($variables['fieldTabs'] ?? [] as $fieldTab) {
        foreach ($fieldTab['layoutElements'] as $layoutElement) {
            $handles[] = $layoutElement['element']->attribute();
        }
    }

    return $handles;
};

// `getEditableCustomFields()` needs Craft 5.7, which added conditions for editing a field.
$acceptedFields = static fn(Code $code): array => method_exists($code->getFieldLayout(), 'getEditableCustomFields') ? $code->getFieldLayout()->getEditableCustomFields($code) : $code->getFieldLayout()->getVisibleCustomFields($code);
$acceptedHandles = static fn(Code $code): array => array_values(array_map(static fn($field) => $field->handle, $acceptedFields($code)));

$settings = Craft::t('app', 'Settings');

$allFields = ['always', 'limited', 'onlyField', 'tabField', 'byValue', 'byValueLimited'];

$code = $newCode(['id' => $codeId, 'voucherId' => $otherVoucherId]);
$variables = $editVariables($code);
check('Tabs that don’t apply to the code’s voucher are left out', $tabLabels($variables) === [$settings, 'Mixed', 'Field Values']);
check('Fields that don’t apply to the code’s voucher are left out', $fieldHandles($variables) === ['always', 'byValue']);
check('Only a field waiting on another field’s value is shown without being accepted yet', array_values(array_diff($fieldHandles($variables), $acceptedHandles($code))) === ['byValue']);
check('Every field a save accepts is shown', array_diff($acceptedHandles($code), $fieldHandles($variables)) === []);

$code = $newCode(['id' => $codeId, 'voucherId' => $voucherId]);
$variables = $editVariables($code);
check('Every tab is shown when the voucher matches', $tabLabels($variables) === [$settings, 'Mixed', 'Limited Fields', 'Limited Tab', 'Field Values']);
check('Every field is shown when the voucher matches', $fieldHandles($variables) === $allFields);
check('Every field a save accepts for the matching voucher is shown', $acceptedHandles($code) === ['always', 'limited', 'onlyField', 'tabField']);

$variables = $editVariables($newCode());
check('A new code without a voucher shows every field', $fieldHandles($variables) === $allFields);

$variables = $editVariables($newCode(['voucherId' => $otherVoucherId]));
check('A new code that failed to save uses the voucher that was picked', $fieldHandles($variables) === ['always', 'byValue']);

// A field whose own conditions match, but that a module hides on saved codes for the other voucher.
if (defined(CustomField::class . '::EVENT_DEFINE_SHOW_IN_FORM')) {
    $moduleLayout = new FieldLayout(['type' => Code::class]);
    $moduleField = new CustomField(new PlainText(['name' => 'Hidden', 'handle' => 'hiddenByModule', 'uid' => StringHelper::UUID()]), ['uid' => StringHelper::UUID()]);
    $moduleField->setElementCondition($fieldValueCondition([], true));
    $moduleTab = new FieldLayoutTab(['layout' => $moduleLayout, 'name' => 'Module', 'uid' => StringHelper::UUID()]);
    $moduleTab->setElements([$moduleField]);
    $moduleLayout->setTabs([$moduleTab]);

    Event::on(CustomField::class, CustomField::EVENT_DEFINE_SHOW_IN_FORM, static function($event) use ($otherVoucherId) {
        if ($event->sender->attribute() === 'hiddenByModule' && $event->element?->voucherId === $otherVoucherId) {
            $event->showInForm = false;
        }
    });

    $moduleHandles = static function(int $id) use ($newCode, $codeId, $moduleLayout, $editVariables, $fieldHandles): array {
        $code = $newCode(['id' => $codeId, 'voucherId' => $id]);
        $code::$testLayout = $moduleLayout;

        return $fieldHandles($editVariables($code));
    };

    check('A field hidden by a module is left out, even with a condition on another field', $moduleHandles($otherVoucherId) === []);
    check('The same field is shown when the module doesn’t hide it', $moduleHandles($voucherId) === ['hiddenByModule']);
} else {
    echo "Fields hidden by a module need Craft 5.3: SKIPPED\n";
}

// A field that's shown to everyone, but can only be edited for one voucher.
if (method_exists(CustomField::class, 'setElementEditCondition')) {
    $lockedField = new CustomField(new PlainText(['name' => 'Locked', 'handle' => 'locked', 'uid' => StringHelper::UUID()]), ['uid' => StringHelper::UUID()]);
    $lockedField->setElementEditCondition($condition());
    $editLayout = new FieldLayout(['type' => Code::class]);
    $editTab = new FieldLayoutTab(['layout' => $editLayout, 'name' => 'Locked', 'uid' => StringHelper::UUID()]);
    $editTab->setElements([$lockedField]);
    $editLayout->setTabs([$editTab]);

    $isReadOnly = static function(array $config) use ($newCode, $editLayout, $editVariables): bool {
        $code = $newCode($config);
        $code::$testLayout = $editLayout;

        return $editVariables($code)['fieldTabs'][0]['layoutElements'][0]['static'];
    };

    check('A field that can’t be edited for the code’s voucher is read-only', $isReadOnly(['id' => $codeId, 'voucherId' => $otherVoucherId]));
    check('A field that can be edited for the code’s voucher isn’t read-only', !$isReadOnly(['id' => $codeId, 'voucherId' => $voucherId]));
    check('A new code without a voucher has no read-only fields', !$isReadOnly([]));
} else {
    echo "Read-only fields need Craft 5.7: SKIPPED\n";
}

echo "Done\n";
