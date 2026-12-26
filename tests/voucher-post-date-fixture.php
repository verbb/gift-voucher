<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// Checks that a blank post date becomes the current time in the site's time zone, including when the first save is refused and
// the form is sent again. The clock and time zone are set here, so results don't depend on when or where this runs.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');

if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}

// Boot the web application, so the date fields render as they do in the control panel.
$_SERVER = array_merge($_SERVER, ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/gift-voucher/vouchers', 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => $craftPath . '/web/index.php', 'HTTP_HOST' => 'localhost', 'SERVER_NAME' => 'localhost', 'SERVER_PORT' => '80', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'fixture']);
ob_start();
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

use craft\db\Query;
use craft\helpers\App;
use craft\helpers\DateTimeHelper;
use craft\i18n\Locale;
use craft\web\Request;
use craft\web\View;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\helpers\VoucherHelper;

$failures = 0;

function check(string $name, bool $condition): void
{
    global $failures;
    $failures += $condition ? 0 : 1;
    fwrite(STDOUT, $name . ': ' . ($condition ? 'PASS' : 'FAIL') . "\n");
}

$source = Voucher::find()->id($voucherId)->status(null)->one();

if (!$source) {
    throw new RuntimeException('GIFT_VOUCHER_TEST_VOUCHER_ID must be an existing voucher.');
}

$elements = $app->getElements();
$originalTimeZone = $app->getTimeZone();
$originalRequest = $app->getRequest();
$originalLocale = $app->getFormattingLocale();
$originalFormatter = $app->getFormatter();
$utc = new DateTimeZone('UTC');
// Craft's locale and formatter keep the time zone they were first used in, so each one needs new ones.
$setTimeZone = static function(string $timeZone) use ($app): void {
    $app->setTimeZone($timeZone);
    $app->set('formattingLocale', new Locale('en-US'));
    $app->set('formatter', $app->getFormattingLocale()->getFormatter());
};

// Post the voucher form, the way the save action does. A blank title is refused.
$save = static function(Voucher $voucher, array $params) use ($app, $elements, $source): bool {
    $request = new Request(['cookieValidationKey' => 'fixture', 'enableCsrfValidation' => false, 'isConsoleRequest' => false, 'isCpRequest' => true]);
    $request->setBodyParams($params + [
        'title' => 'Post date fixture',
        'slug' => $voucher->slug ?: 'post-date-' . bin2hex(random_bytes(4)),
        'sku' => $voucher->sku ?: 'POST-DATE-' . bin2hex(random_bytes(4)),
        'price' => '10',
        'enabled' => '1',
        'customAmount' => '',
        'promotable' => '1',
        'availableForPurchase' => '1',
        'taxCategoryId' => $source->taxCategoryId,
        'shippingCategoryId' => $source->shippingCategoryId,
        'postDate' => ['date' => '', 'time' => ''],
        'expiryDate' => ['date' => '', 'time' => ''],
    ]);
    $app->set('request', $request);
    $voucher->clearErrors();

    return $elements->saveElement(VoucherHelper::populateVoucherFromPost($voucher, $request));
};
// What the browser posts for Post Date when the form is shown again. Craft's script fills in the time from the date's own hours.
$postDateField = static function(Voucher $voucher) use ($app): array {
    $app->set('view', App::viewConfig());
    $view = $app->getView();
    $html = $view->renderString("{% import 'gift-voucher/vouchers/_fields' as fields %}{{ fields.generalMetaFields(voucher) }}", ['voucher' => $voucher], View::TEMPLATE_MODE_CP);
    $script = implode("\n", array_merge(...array_values($view->js ?: [[]])));
    preg_match('/<input[^>]*name="postDate\[date\]"[^>]*>/', $html, $input);
    preg_match('/\bvalue="([^"]*)"/', $input[0] ?? '', $date);
    $field = ['date' => $date[1] ?? '', 'time' => '', 'locale' => 'en-US', 'timezone' => $app->getTimeZone()];

    // Expiry Date is always blank here, so only Post Date sets a time.
    if (preg_match('/\'setTime\', (\d+)\*3600 \+ (\d+)\*60/', $script, $time)) {
        $field['time'] = (new DateTime())->setTime((int)$time[1], (int)$time[2])->format('g:i A');
    }

    return $field;
};
$stored = static fn(Voucher $voucher): ?string => (new Query())->select(['postDate'])->from('{{%giftvoucher_vouchers}}')->where(['id' => $voucher->id])->scalar() ?: null;
$newVoucher = static fn(): Voucher => new Voucher(['typeId' => $source->typeId, 'siteId' => $source->siteId]);
$load = static fn(Voucher $voucher): Voucher => Voucher::find()->id($voucher->id)->siteId($source->siteId)->status(null)->one();

$transaction = $app->getDb()->beginTransaction();

try {
    foreach ([
        ['America/Los_Angeles', '2026-07-15 19:00:00'], // noon, behind UTC with daylight saving
        ['America/Los_Angeles', '2026-12-16 02:00:00'], // 6 pm, when UTC is already on the next day
        ['Asia/Kolkata', '2026-12-25 20:36:00'], // 2:06 am, ahead of UTC by a half hour as well
        ['Australia/Sydney', '2026-01-14 03:00:00'], // 2 pm, ahead of UTC with daylight saving
        ['Europe/London', '2026-07-14 23:30:00'], // 12:30 am, when UTC is still on the day before
        ['UTC', '2026-07-15 19:00:00'],
    ] as [$timeZone, $now]) {
        $setTimeZone($timeZone);
        DateTimeHelper::pause(new DateTime($now, $utc));

        try {
            $name = "$timeZone, " . (new DateTime($now, $utc))->setTimezone(new DateTimeZone($timeZone))->format('j M g:i a');

            $voucher = $newVoucher();
            check("$name: a voucher is dated now", $save($voucher, []) && $stored($voucher) === $now);

            $refused = $newVoucher();
            check("$name: a voucher without a title is refused", !$save($refused, ['title' => '']));
            // Sending the form again is a new request, so it starts from a new voucher.
            $voucher = $newVoucher();
            check("$name: with the title added, it’s still dated now", $save($voucher, ['postDate' => $postDateField($refused)]) && $stored($voucher) === $now);
            check("$name: it’s live", $voucher->getStatus() === Voucher::STATUS_LIVE);
        } finally {
            DateTimeHelper::resume();
        }
    }

    // Existing vouchers, at noon in Los Angeles
    $now = '2026-07-15 19:00:00';
    $setTimeZone('America/Los_Angeles');
    DateTimeHelper::pause(new DateTime($now, $utc));

    try {
        $voucher = $newVoucher();
        $typed = ['date' => '7/1/2026', 'time' => '9:30 AM', 'locale' => 'en-US', 'timezone' => 'America/Los_Angeles'];
        check('A post date that was typed in is saved as it is', $save($voucher, ['postDate' => $typed]) && $stored($voucher) === '2026-07-01 16:30:00');

        $refused = $load($voucher);
        check('An existing voucher without a title is refused', !$save($refused, ['title' => '', 'postDate' => $typed]));
        check('Its post date is kept', $save($load($voucher), ['postDate' => $postDateField($refused)]) && $stored($voucher) === '2026-07-01 16:30:00');

        $refused = $load($voucher);
        check('An existing voucher with its post date cleared and no title is refused', !$save($refused, ['title' => '']));
        check('With the title added, it’s dated now', $save($load($voucher), ['postDate' => $postDateField($refused)]) && $stored($voucher) === $now);

        $voucher = $newVoucher();
        check('A disabled voucher keeps a blank post date', $save($voucher, ['enabled' => '']) && $stored($voucher) === null);
        $refused = $load($voucher);
        check('A disabled voucher that’s turned on without a title is refused', !$save($refused, ['title' => '']));
        check('With the title added, it’s dated now when it’s turned on', $save($load($voucher), ['postDate' => $postDateField($refused)]) && $stored($voucher) === $now);
    } finally {
        DateTimeHelper::resume();
    }
} finally {
    $transaction->rollBack();
    $app->set('formattingLocale', $originalLocale);
    $app->set('formatter', $originalFormatter);
    $app->set('request', $originalRequest);
    $app->setTimeZone($originalTimeZone);
    ob_end_clean();
}

exit($failures ? 1 : 0);
