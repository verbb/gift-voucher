<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
if (!$craftPath) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT for a development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\events\VoucherTypeEvent;
use verbb\giftvoucher\models\VoucherType;
use verbb\giftvoucher\models\VoucherTypeSite;
use verbb\giftvoucher\services\VoucherTypes;
use yii\base\Event;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

$voucherTypes = GiftVoucher::$plugin->getVoucherTypes();
$handle = 'gvEventsFixture' . bin2hex(random_bytes(4));

// Class-level listeners, as the events documentation shows.
$before = [];
$after = [];
Event::on(VoucherTypes::class, VoucherTypes::EVENT_BEFORE_SAVE_VOUCHERTYPE, function(VoucherTypeEvent $event) use (&$before): void {
    $before[] = $event->isNew;
});
Event::on(VoucherTypes::class, VoucherTypes::EVENT_AFTER_SAVE_VOUCHERTYPE, function(VoucherTypeEvent $event) use (&$after, $handle): void {
    if ($event->voucherType->handle === $handle) {
        $after[] = $event->isNew;
    }
});

// This script never runs the request that flushes project config, so the voucher type only exists in memory.
// The transaction rolls back the records the project config handlers write.
$transaction = Craft::$app->getDb()->beginTransaction();
try {
    $voucherType = new VoucherType([
        'name' => 'Events fixture ' . $handle,
        'handle' => $handle,
    ]);
    // Saving requires settings for every site, so the fixture also runs on multi-site installs.
    $siteSettings = [];
    foreach (Craft::$app->getSites()->getAllSiteIds() as $siteId) {
        $siteSettings[$siteId] = new VoucherTypeSite([
            'siteId' => $siteId,
            'hasUrls' => false,
        ]);
    }
    $voucherType->setSiteSettings($siteSettings);

    check('The new voucher type saves', $voucherTypes->saveVoucherType($voucherType) && $voucherType->id);
    check('beforeSaveVoucherType reports a new voucher type', $before === [true]);
    check('afterSaveVoucherType fires once for the new voucher type', count($after) === 1);
    check('afterSaveVoucherType reports a new voucher type', $after[0] === true);

    // Change a value, otherwise project config skips the unchanged data and no handler runs.
    $voucherType->name .= ' edited';
    check('The existing voucher type saves', $voucherTypes->saveVoucherType($voucherType));
    check('beforeSaveVoucherType reports an existing voucher type', $before === [true, false]);
    check('afterSaveVoucherType fires once for the existing voucher type', count($after) === 2);
    check('afterSaveVoucherType reports an existing voucher type', $after[1] === false);
} finally {
    $transaction->rollBack();
}
