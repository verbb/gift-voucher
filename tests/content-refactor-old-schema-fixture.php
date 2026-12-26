<?php
// Run only against a disposable Craft 5 development application with Commerce and Gift Voucher installed.
// Puts the voucher types table back to the way 3.0.19 and earlier left it, with a Craft 4 style `content` table, then runs
// the two migrations an upgrade would. MySQL can't roll table changes back, so it restores the column and its values
// itself, and refuses to run when a `content` table already exists.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherTypeId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_TYPE_ID');
if (!$craftPath || !$voucherTypeId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_TYPE_ID for a disposable development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\commerce\Plugin as Commerce;
use craft\db\Query;
use craft\db\Table;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\migrations\m231229_000000_content_refactor;
use verbb\giftvoucher\migrations\m251119_000000_voucher_type_description;
use verbb\giftvoucher\services\VoucherTypes;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

$db = Craft::$app->getDb();
$content = '{{%content}}';
$voucherTypes = '{{%giftvoucher_vouchertypes}}';
if ($db->tableExists($content)) {
    throw new RuntimeException('A legacy content table already exists. Run this only on a disposable site without one.');
}

$commerce = Commerce::getInstance();
$voucher = new Voucher([
    'typeId' => $voucherTypeId,
    'title' => 'Old schema fixture',
    'sku' => 'OLD-SCHEMA-' . bin2hex(random_bytes(6)),
    'price' => 10,
    'taxCategoryId' => $commerce->getTaxCategories()->getDefaultTaxCategory()->id,
    'shippingCategoryId' => $commerce->getShippingCategories()->getDefaultShippingCategory($commerce->getStores()->getPrimaryStore()->id)->id,
]);
if (!Craft::$app->getElements()->saveElement($voucher, false)) {
    throw new RuntimeException('Unable to save the fixture voucher.');
}

$descriptionFormats = (new Query())->select(['id', 'descriptionFormat'])->from($voucherTypes)->pairs();
$run = static function(object $migration): void {
    ob_start();
    $result = $migration->up(true);
    ob_end_clean();
    if ($result === false) {
        throw new RuntimeException('Migration failed: ' . get_class($migration));
    }
};

try {
    // Craft 4 kept titles in the content table.
    $db->createCommand()->createTable($content, [
        'id' => 'pk',
        'elementId' => 'integer NOT NULL',
        'siteId' => 'integer NOT NULL',
        'title' => 'string',
    ])->execute();
    $db->createCommand()->insert($content, ['elementId' => $voucher->id, 'siteId' => $voucher->siteId, 'title' => 'Title from Craft 4'])->execute();
    $db->createCommand()->update(Table::ELEMENTS_SITES, ['title' => null], ['elementId' => $voucher->id])->execute();
    $db->createCommand()->dropColumn($voucherTypes, 'descriptionFormat')->execute();
    $db->getSchema()->refresh();
    // Forget the voucher types loaded while saving the voucher, as an upgrade starts without them.
    GiftVoucher::$plugin->set('voucherTypes', VoucherTypes::class);

    $run(new m231229_000000_content_refactor());
    $title = (new Query())->select('title')->from(Table::ELEMENTS_SITES)->where(['elementId' => $voucher->id, 'siteId' => $voucher->siteId])->scalar();
    check('The content refactor runs before the description format column exists', $title === 'Title from Craft 4');
    check('The emptied content table is dropped', !$db->tableExists($content));

    $run(new m251119_000000_voucher_type_description());
    $db->getSchema()->refresh();
    check('The later migration adds the column', $db->columnExists($voucherTypes, 'descriptionFormat'));
    GiftVoucher::$plugin->set('voucherTypes', VoucherTypes::class);
    check('Voucher types load once the migrations have run', GiftVoucher::$plugin->getVoucherTypes()->getVoucherTypeById($voucherTypeId) !== null);
} finally {
    if (!$db->columnExists($voucherTypes, 'descriptionFormat')) {
        $run(new m251119_000000_voucher_type_description());
    }
    foreach ($descriptionFormats as $id => $descriptionFormat) {
        $db->createCommand()->update($voucherTypes, ['descriptionFormat' => $descriptionFormat], ['id' => $id], updateTimestamp: false)->execute();
    }
    $db->getSchema()->refresh();
    if ($db->tableExists($content)) {
        $db->createCommand()->dropTable($content)->execute();
    }
    GiftVoucher::$plugin->set('voucherTypes', VoucherTypes::class);
    Craft::$app->getElements()->deleteElement($voucher, true);
}

echo "Content refactor old schema fixture complete.\n";
