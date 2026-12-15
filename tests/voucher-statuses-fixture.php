<?php
// Run with an installed Craft 5 and Commerce vendor directory. No application or database is needed: it checks the
// status list Craft reads for the Vouchers index status menu, status conditions and element selector modals.
$vendor = getenv('GIFT_VOUCHER_TEST_VENDOR') ?: dirname(__DIR__) . '/vendor';
require $vendor . '/autoload.php';
require $vendor . '/yiisoft/yii2/Yii.php';
require $vendor . '/craftcms/cms/src/Craft.php';
require __DIR__ . '/../src/elements/Voucher.php';

use verbb\giftvoucher\elements\Voucher;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }

    echo $name . ": PASS\n";
}

function voucher(?string $postDate, ?string $expiryDate = null, bool $enabled = true): Voucher
{
    // Skip the element constructor, which needs a full application; getStatus() only reads these properties.
    $voucher = (new ReflectionClass(Voucher::class))->newInstanceWithoutConstructor();
    $voucher->enabled = $enabled;
    $voucher->postDate = $postDate ? new DateTime($postDate) : null;
    $voucher->expiryDate = $expiryDate ? new DateTime($expiryDate) : null;

    return $voucher;
}

// Craft reads the static statuses() (View::renderElementIndex, StatusConditionRule, ElementSelectorModalsController).
$statuses = Voucher::statuses();

check('The index status menu lists Live, Pending, Expired, Enabled and Disabled', array_keys($statuses) === [
    Voucher::STATUS_LIVE,
    Voucher::STATUS_PENDING,
    Voucher::STATUS_EXPIRED,
    Voucher::STATUS_ENABLED,
    Voucher::STATUS_DISABLED,
]);

check('The status labels are the plugin\'s own', array_values($statuses) === ['Live', 'Pending', 'Expired', 'Enabled', 'Disabled']);
check('getStatuses() still returns the same list', voucher('-1 day')->getStatuses() === $statuses);

// Every status a saved voucher reports must be selectable in the menu. Enabled vouchers always get a post date on save.
foreach ([
    'live' => voucher('-2 days'),
    'pending' => voucher('+10 days'),
    'expired' => voucher('-2 days', '-1 day'),
    'disabled' => voucher('-2 days', null, false),
] as $expected => $voucher) {
    check("The {$expected} voucher's status is in the menu", $voucher->getStatus() === $expected && isset($statuses[$expected]));
}
