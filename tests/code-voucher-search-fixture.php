<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// Checks that moving a code to another voucher updates the voucher name it's searched by. It reads the stored keywords,
// because MySQL's full-text search can't see rows that haven't been committed.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');

if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\events\ElementEvent;
use craft\services\Elements;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\Voucher;
use yii\base\Event;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }

    echo $name . ": PASS\n";
}

function saveOrFail(ElementInterface $element): void
{
    if (!Craft::$app->getElements()->saveElement($element)) {
        throw new RuntimeException(json_encode($element->getErrors()));
    }
}

$source = Voucher::find()->id($voucherId)->status(null)->one();

if (!$source) {
    throw new RuntimeException('GIFT_VOUCHER_TEST_VOUCHER_ID must be an existing voucher.');
}

$elements = Craft::$app->getElements();

// Count the times Craft updates the search index for a code
$updates = 0;
$countUpdates = static function(ElementEvent $event) use (&$updates): void {
    if ($event->element instanceof Code) {
        $updates++;
    }
};
Event::on(Elements::class, Elements::EVENT_BEFORE_UPDATE_SEARCH_INDEX, $countUpdates);

$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $suffix = bin2hex(random_bytes(4));

    $newVoucher = static function(string $name) use ($source, $suffix): Voucher {
        $voucher = new Voucher([
            'typeId' => $source->typeId,
            'siteId' => $source->siteId,
            'taxCategoryId' => $source->taxCategoryId,
            'shippingCategoryId' => $source->shippingCategoryId,
            'title' => $name . $suffix,
            'slug' => $name . $suffix,
            'sku' => $name . $suffix,
            'price' => 50,
            'enabled' => true,
        ]);
        saveOrFail($voucher);

        return $voucher;
    };

    $birthday = $newVoucher('birthday');
    $christmas = $newVoucher('christmas');

    $code = new Code([
        'voucherId' => $birthday->id,
        'codeKey' => 'SEARCH-' . strtoupper($suffix),
        'originalAmount' => 50,
        'currentAmount' => 50,
        'enabled' => true,
    ]);
    saveOrFail($code);

    $load = static fn(): Code => Code::find()->id($code->id)->status(null)->one();
    $keywords = static fn(string $attribute): string => trim((string)(new Query())
        ->select(['keywords'])
        ->from(Table::SEARCHINDEX)
        ->where(['elementId' => $code->id, 'attribute' => $attribute])
        ->scalar());

    // Craft stores attribute names in lowercase
    $codeKeywords = $keywords('codekey');
    check('A new code is indexed under its voucher', $keywords('vouchername') === 'birthday' . $suffix && $codeKeywords !== '');

    // A save that doesn't move the code has nothing to update
    $updates = 0;
    $loaded = $load();
    $loaded->currentAmount = 40;
    saveOrFail($loaded);
    check('Saving a code without moving it doesn\'t update the search index', $updates === 0);

    // Move it. The voucher is posted as a string by the control panel.
    $loaded = $load();
    check('The code still has its first voucher', $loaded->getVoucher()?->id === $birthday->id);
    $loaded->voucherId = (string)$christmas->id;
    saveOrFail($loaded);
    check('A moved code is indexed under its new voucher', $keywords('vouchername') === 'christmas' . $suffix);
    check('Its code is still indexed', $keywords('codekey') === $codeKeywords);
    check('The search index is updated once', $updates === 1);

    saveOrFail($loaded);
    check('Saving the moved code again doesn\'t update the search index', $updates === 1);

    // Move the same object back
    $loaded->voucherId = $birthday->id;
    saveOrFail($loaded);
    check('A code can be moved back', $keywords('vouchername') === 'birthday' . $suffix && $updates === 2);

    // A code moved before this fix has the new voucher stored, and the old one in the search index
    Craft::$app->getDb()->createCommand()->update('{{%giftvoucher_codes}}', ['voucherId' => $christmas->id], ['id' => $code->id])->execute();
    saveOrFail($load());
    check('A plain save leaves an already moved code as it was', $keywords('vouchername') === 'birthday' . $suffix);
    $elements->resaveElements(Code::find()->id($code->id)->status(null), false, true, true);
    check('Resaving with the search index option corrects an already moved code', $keywords('vouchername') === 'christmas' . $suffix);
} finally {
    $transaction->rollBack();
    Event::off(Elements::class, Elements::EVENT_BEFORE_UPDATE_SEARCH_INDEX, $countUpdates);
}
