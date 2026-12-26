<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back, and
// nothing is added to the queue.
// Checks that a changed description format resaves the type's vouchers, so the descriptions Commerce stores for them change too.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');

if (!$craftPath) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\commerce\Plugin as Commerce;
use craft\db\Query;
use craft\events\ConfigEvent;
use craft\queue\jobs\ResaveElements;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\models\VoucherType;
use verbb\giftvoucher\models\VoucherTypeSite;
use verbb\giftvoucher\services\VoucherTypes;
use yii\base\Event;
use yii\queue\PushEvent;
use yii\queue\Queue;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }

    echo $name . ": PASS\n";
}

$commerce = Commerce::getInstance();
$elements = Craft::$app->getElements();
$voucherTypes = GiftVoucher::$plugin->getVoucherTypes();
$siteIds = Craft::$app->getSites()->getAllSiteIds();
$store = $commerce->getStores()->getPrimaryStore();

// Keep every job out of the real queue, and collect the ones that resave vouchers.
$jobs = [];
Event::on(Queue::class, Queue::EVENT_BEFORE_PUSH, static function(PushEvent $event) use (&$jobs): void {
    if ($event->job instanceof ResaveElements && $event->job->elementType === Voucher::class) {
        $jobs[] = $event->job;
    }

    $event->handled = true;
});
$takeJobs = static function() use (&$jobs): array {
    $taken = $jobs;
    $jobs = [];

    return $taken;
};

// This script never runs the request that flushes project config, so the voucher types only exist in memory.
// The transaction rolls back the records the project config handlers write.
$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $newVoucherType = static function(?string $descriptionFormat) use ($siteIds, $voucherTypes): VoucherType {
        $handle = 'gvDescriptionFixture' . bin2hex(random_bytes(4));
        $voucherType = new VoucherType(['name' => $handle, 'handle' => $handle, 'descriptionFormat' => $descriptionFormat]);
        $siteSettings = [];

        foreach ($siteIds as $siteId) {
            $siteSettings[$siteId] = new VoucherTypeSite(['siteId' => $siteId, 'hasUrls' => false]);
        }

        $voucherType->setSiteSettings($siteSettings);

        if (!$voucherTypes->saveVoucherType($voucherType)) {
            throw new RuntimeException(json_encode($voucherType->getErrors()));
        }

        return $voucherType;
    };
    $newVoucher = static function(VoucherType $voucherType, string $title, array $attributes = []) use ($commerce, $elements, $store): Voucher {
        $voucher = new Voucher();
        $voucher->typeId = $voucherType->id;
        $voucher->title = $title;
        $voucher->sku = 'DESCRIPTION-' . bin2hex(random_bytes(6));
        $voucher->price = 50;
        $voucher->taxCategoryId = $commerce->getTaxCategories()->getDefaultTaxCategory()->id;
        $voucher->shippingCategoryId = $commerce->getShippingCategories()->getDefaultShippingCategory($store->id)->id;
        Craft::configure($voucher, $attributes);

        if (!$elements->saveElement($voucher)) {
            throw new RuntimeException(json_encode($voucher->getErrors()));
        }

        return $voucher;
    };

    $voucherType = $newVoucherType(null);
    $newVoucherType('New: {title}');
    check('A new voucher type queues no resave, with or without a format', $takeJobs() === []);

    $vouchers = [
        'Live' => $newVoucher($voucherType, 'Live'),
        'Disabled' => $newVoucher($voucherType, 'Disabled', ['enabled' => false]),
        'Expired' => $newVoucher($voucherType, 'Expired', ['postDate' => new DateTime('-2 years'), 'expiryDate' => new DateTime('-1 year')]),
        'Pending' => $newVoucher($voucherType, 'Pending', ['postDate' => new DateTime('+1 year')]),
    ];
    $voucherIds = array_column($vouchers, 'id');
    $code = new Code([
        'voucherId' => $vouchers['Live']->id,
        'codeKey' => 'DESCRIPTION-' . bin2hex(random_bytes(8)),
        'originalAmount' => 50,
        'currentAmount' => 12.5,
        'expiryDate' => new DateTime('+3 months'),
        'enabled' => true,
    ]);

    if (!$elements->saveElement($code)) {
        throw new RuntimeException(json_encode($code->getErrors()));
    }

    $descriptions = static fn(): array => (new Query())
        ->select(['id', 'description'])
        ->from('{{%commerce_purchasables}}')
        ->where(['id' => $voucherIds])
        ->pairs();
    $expected = static function(string $prefix) use ($vouchers): array {
        $result = [];

        foreach ($vouchers as $title => $voucher) {
            $result[$voucher->id] = $prefix . $title;
        }

        return $result;
    };
    $savedValues = static fn(): array => [
        (new Query())->select(['id', 'sku', 'price', 'customAmount', 'postDate', 'expiryDate'])->from('{{%giftvoucher_vouchers}}')->where(['id' => $voucherIds])->orderBy('id')->all(),
        (new Query())->from('{{%giftvoucher_codes}}')->where(['id' => $code->id])->one(),
    ];
    // Runs what the job would, on the elements the job would find.
    $runJob = static function(ResaveElements $job) use ($elements): void {
        $query = $job->elementType::find();
        Craft::configure($query, $job->criteria);
        $elements->resaveElements($query);
    };

    check('Each voucher starts with its title as the stored description', $descriptions() == $expected(''));
    $before = $savedValues();
    $takeJobs();

    $voucherType->name .= ' edited';
    $voucherType->skuFormat = 'CHANGED-{id}';
    $voucherTypes->saveVoucherType($voucherType);
    check('Other changes queue no resave', $takeJobs() === []);

    $voucherType->name .= ' again';
    $voucherType->descriptionFormat = '';
    $voucherTypes->saveVoucherType($voucherType);
    check('A blank format in place of no format queues no resave', $takeJobs() === []);

    $voucherType->descriptionFormat = 'Gift card: {title}';
    $voucherTypes->saveVoucherType($voucherType);
    $queued = $takeJobs();
    check('A changed format queues one resave', count($queued) === 1);
    check('It covers this type only, on every site and status', $queued[0]->criteria == ['siteId' => '*', 'status' => null, 'typeId' => $voucherType->id]);

    $runJob($queued[0]);
    check('Live, disabled, expired and pending vouchers get the new stored description', $descriptions() == $expected('Gift card: '));
    check('Voucher prices, SKUs and dates, and the code, are unchanged', $savedValues() == $before);
    $takeJobs();

    // Applying project config on another environment calls the same handler, with no control panel save.
    $applyFormat = static function(?string $format) use ($voucherType, $voucherTypes): void {
        $voucherTypes->handleChangedVoucherType(new ConfigEvent([
            'path' => VoucherTypes::CONFIG_VOUCHERTYPES_KEY . '.' . $voucherType->uid,
            'tokenMatches' => [$voucherType->uid],
            'newValue' => ['descriptionFormat' => $format] + $voucherType->getConfig(),
        ]));
    };
    $applyFormat('Gift card: {title}');
    check('Applying the same config again queues no resave', $takeJobs() === []);

    $applyFormat('Voucher: {title}');
    $queued = $takeJobs();
    check('Applying config with a changed format queues one resave', count($queued) === 1);
    $runJob($queued[0]);
    check('The applied format reaches the stored descriptions', $descriptions() == $expected('Voucher: '));
    $takeJobs();

    $applyFormat(null);
    $queued = $takeJobs();
    check('Removing the format queues one resave', count($queued) === 1);
    $runJob($queued[0]);
    check('Without a format, the stored descriptions go back to the titles', $descriptions() == $expected(''));
} finally {
    $transaction->rollBack();
}
