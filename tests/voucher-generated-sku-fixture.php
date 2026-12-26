<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// Posts the voucher form with a blank SKU, and checks that the automatic SKU is built from the values the voucher is saved with.
// New vouchers use the configured voucher's type, whose field layout must have no required fields. The custom field checks
// need another voucher type with a Plain Text field, and are skipped without one. Voucher types are only changed in memory.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');

if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}

// Boot the web application, so the real controllers and form run.
$_SERVER = array_merge($_SERVER, ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/gift-voucher/vouchers', 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => $craftPath . '/web/index.php', 'HTTP_HOST' => 'localhost', 'SERVER_NAME' => 'localhost', 'SERVER_PORT' => '80', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'fixture']);
ob_start();
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

use craft\commerce\web\twig\Extension as CommerceExtension;
use craft\db\Query;
use craft\elements\User;
use craft\events\ModelEvent;
use craft\fields\PlainText;
use craft\helpers\App;
use craft\web\Request;
use craft\web\Response;
use craft\web\View;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\helpers\VoucherHelper;
use yii\base\Event;

$failures = 0;

function check(string $name, bool $condition): void
{
    global $failures;
    $failures += $condition ? 0 : 1;
    fwrite(STDOUT, $name . ': ' . ($condition ? 'PASS' : 'FAIL') . "\n");
}

$plugin = GiftVoucher::$plugin;
// Plugins choose their console controllers when PHP runs from the command line.
$plugin->controllerNamespace = 'verbb\\giftvoucher\\controllers';

$source = Voucher::find()->id($voucherId)->status(null)->one();
$admin = User::find()->admin()->status(null)->one();

if (!$source || !$admin) {
    throw new RuntimeException('The voucher or an admin was not found.');
}

$suffix = bin2hex(random_bytes(4));
$load = static fn(int $id): Voucher => Voucher::find()->id($id)->siteId($source->siteId)->status(null)->one();
$find = static fn(string $title): ?Voucher => Voucher::find()->title($title)->siteId($source->siteId)->status(null)->orderBy(['elements.id' => SORT_DESC])->one();
// The SKU, if the plugin's table and Commerce's agree on it
$storedSku = static function(?Voucher $voucher): ?string {
    $sku = static fn(string $table): string => (string)(new Query())->select('sku')->from($table)->where(['id' => $voucher?->id])->scalar();

    return $sku('{{%giftvoucher_vouchers}}') === $sku('{{%commerce_purchasables}}') ? $sku('{{%giftvoucher_vouchers}}') : null;
};

$request = static function(array $body) use ($app, $source): Request {
    $request = new Request(['cookieValidationKey' => 'fixture', 'enableCsrfValidation' => false, 'isConsoleRequest' => false]);
    $request->setIsCpRequest(true);
    $request->getHeaders()->set('X-Http-Method-Override', 'POST');
    $request->setBodyParams($body + [
        'typeId' => $source->typeId,
        'siteId' => $source->siteId,
        'slug' => '',
        'sku' => '',
        'price' => '50',
        'enabled' => '1',
        'enabledForSite' => '1',
        'customAmount' => '',
        'promotable' => '1',
        'availableForPurchase' => '1',
        'taxCategoryId' => $source->taxCategoryId,
        'shippingCategoryId' => $source->shippingCategoryId,
    ]);
    $app->set('request', $request);

    return $request;
};
// Posts the form. Returns null once saved, or the voucher the form is shown again with.
$save = static function(array $body, string $action = 'vouchers/save') use ($admin, $app, $plugin, $request): ?Voucher {
    $request($body);
    $app->set('response', new Response());
    $app->set('view', App::viewConfig());
    // Commerce only adds its filters to the view it started with.
    $app->getView()->registerTwigExtension(new CommerceExtension());
    $app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
    $app->getUser()->setIdentity($admin);
    // Craft caches the user's sites for the length of a request.
    (fn() => $this->_editableSiteIds = null)->call($app->getSites());
    $app->getUrlManager()->setRouteParams([], false);

    return $plugin->runAction($action, []) ? null : $app->getUrlManager()->getRouteParams()['voucher'];
};
// The value of the SKU field in the form
$shownSku = static function(?Voucher $voucher) use ($app): ?string {
    if (!$voucher) {
        return null;
    }

    $html = $app->getView()->renderString("{% import 'gift-voucher/vouchers/_fields' as fields %}{{ fields.generalFields(voucher) }}", ['voucher' => $voucher], View::TEMPLATE_MODE_CP);
    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="utf-8"?><form>' . $html . '</form>');

    return (new DOMXPath($document))->evaluate('string(//input[@name="sku"]/@value)');
};

$voucherType = $source->getType();
$siteSettings = $voucherType->getSiteSettings()[$source->siteId];
$original = [$voucherType->skuFormat, $siteSettings->hasUrls, $siteSettings->uriFormat];
$transaction = $app->getDb()->beginTransaction();

try {
    // The prefix is new for each run, so the unfinished SKU isn't taken yet
    $prefix = 'GEN' . $suffix . '-';
    $voucherType->skuFormat = $prefix . '{slug}';
    $siteSettings->hasUrls = true;
    $siteSettings->uriFormat = 'generated-sku/{slug}';

    // The title is left out of the first save
    foreach (['first', 'second'] as $name) {
        $voucher = $save(['title' => '']);
        check("The {$name} voucher is refused without a title, with no error on SKU", $voucher && $voucher->hasErrors('title') && !$voucher->hasErrors('sku'));
        check('The form comes back with a blank SKU', $shownSku($voucher) === '');

        // Post back what the form shows, with the title added
        $voucher = $save(['title' => "{$name} {$suffix}", 'slug' => "{$name}-{$suffix}", 'sku' => (string)$shownSku($voucher)]);
        check("The {$name} voucher then saves with its full SKU", $voucher === null && $storedSku($find("{$name} {$suffix}")) === "{$prefix}{$name}-{$suffix}");
    }

    // Craft fills in a blank slug, and adds a number to one that's taken
    check('A voucher with a cleared slug saves', $save(['title' => "cleared {$suffix}"]) === null);
    check('Its SKU has the slug Craft gave it', $storedSku($find("cleared {$suffix}")) === "{$prefix}cleared-{$suffix}");
    check('A disabled voucher with a cleared slug saves', $save(['title' => "off {$suffix}", 'enabled' => '']) === null);
    check('Its SKU has the slug Craft gave it as well', $storedSku($find("off {$suffix}")) === "{$prefix}off-{$suffix}");
    check('A second voucher with the same title saves', $save(['title' => "cleared {$suffix}"]) === null);
    $voucher = $find("cleared {$suffix}");
    check('Its SKU has the slug Craft changed', $voucher?->slug === "cleared-{$suffix}-2" && $storedSku($voucher) === $prefix . $voucher->slug);

    // A module can stop a save before the voucher is validated
    $stop = static function(ModelEvent $event): void {
        $event->isValid = false;
    };
    Event::on(Voucher::class, Voucher::EVENT_BEFORE_SAVE, $stop);
    $voucher = $save(['title' => "stopped {$suffix}"]);
    Event::off(Voucher::class, Voucher::EVENT_BEFORE_SAVE, $stop);
    check('A voucher that a module refuses comes back with a blank SKU', $voucher && !$voucher->hasErrors() && $shownSku($voucher) === '');

    // What staff enter is kept
    $voucher = $save(['title' => '', 'sku' => "TYPED-{$suffix}"]);
    check('A SKU that staff entered stays in the form', $shownSku($voucher) === "TYPED-{$suffix}");
    check('A voucher with a SKU that staff entered saves', $save(['title' => "typed {$suffix}", 'sku' => "TAKEN-{$suffix}"]) === null);
    $voucher = $save(['title' => '', 'sku' => "TAKEN-{$suffix}"]);
    check('Another voucher with the same SKU gets an error on it, along with the others', $voucher && $voucher->hasErrors('title') && $voucher->hasErrors('sku') && $shownSku($voucher) === "TAKEN-{$suffix}");

    // A voucher that was saved with an unfinished SKU, before this was fixed
    $oldPrefix = 'OLD' . $suffix . '-';
    $voucherType->skuFormat = $oldPrefix . '{slug}';
    check('A voucher with an unfinished SKU saves', $save(['title' => "old {$suffix}", 'slug' => "old-{$suffix}", 'sku' => $oldPrefix]) === null);
    $old = $find("old {$suffix}");
    $form = ['voucherId' => $old->id, 'title' => $old->title, 'slug' => $old->slug];
    check('Saving it again keeps the SKU', $save($form + ['sku' => $shownSku($old)]) === null && $storedSku($old) === $oldPrefix);

    $voucher = $save(['title' => '']);
    check('It doesn’t cause a SKU error on a new voucher', $voucher && $voucher->hasErrors('title') && !$voucher->hasErrors('sku') && $shownSku($voucher) === '');

    $voucher = $save(['title' => ''] + $form + ['sku' => '']);
    check('Clearing its SKU and title is refused, and leaves the SKU blank', $voucher && $voucher->hasErrors('title') && $shownSku($voucher) === '' && $storedSku($old) === $oldPrefix);
    check('Clearing its SKU gives it the full one', $save($form + ['sku' => '']) === null && $storedSku($old) === "{$oldPrefix}old-{$suffix}");

    // A slideout, and custom code, save a voucher without the form
    $voucher = $load($old->id);
    $voucher->slug = "renamed-{$suffix}";
    check('Changing a voucher’s slug in a slideout keeps its SKU', $app->getElements()->saveElement($voucher) && $storedSku($old) === "{$oldPrefix}old-{$suffix}");

    $voucher = VoucherHelper::populateVoucherFromPost($load($old->id), $request($form + ['sku' => '']));
    check('A voucher filled in from the form has a SKU before it’s validated, as a preview needs', $voucher->sku === "{$oldPrefix}old-{$suffix}");
    $app->getElements()->saveElement($voucher);
    $voucher->slug = "renamed-again-{$suffix}";
    check('Saving the same voucher object again keeps its SKU', $app->getElements()->saveElement($voucher) && $storedSku($old) === "{$oldPrefix}old-{$suffix}");

    // Save as a new gift voucher
    $voucher = $save(['title' => ''] + $form + ['sku' => ''], 'vouchers/duplicate');
    check('Saving as a new voucher without a title is refused, with no error on SKU', $voucher && $voucher->hasErrors('title') && !$voucher->hasErrors('sku') && $shownSku($voucher) === "{$oldPrefix}old-{$suffix}");
    check('Saving as a new voucher with a cleared slug and SKU works', $save(['title' => "copy {$suffix}", 'slug' => ''] + $form + ['sku' => ''], 'vouchers/duplicate') === null);
    check('The copy has its own full SKU', $storedSku($find("copy {$suffix}")) === "{$oldPrefix}copy-{$suffix}" && $storedSku($old) === "{$oldPrefix}old-{$suffix}");

    // A generated SKU that's finished, but taken
    $voucherType->skuFormat = "{$prefix}fixed";
    check('A voucher with a fixed SKU format saves', $save(['title' => "fixed {$suffix}"]) === null && $storedSku($find("fixed {$suffix}")) === "{$prefix}fixed");
    $voucher = $save(['title' => "fixed again {$suffix}"]);
    check('A generated SKU that’s taken stays in the form, beside its error', $voucher && array_keys($voucher->getErrors()) === ['sku'] && $shownSku($voucher) === "{$prefix}fixed");

    // Nothing to fill it in with
    $voucherType->skuFormat = null;
    $voucher = $save(['title' => "none {$suffix}"]);
    check('A blank SKU is still refused without a format', $voucher && array_keys($voucher->getErrors()) === ['sku']);

    // A required custom field that's left out of the first save
    $fieldType = $layoutElement = null;

    foreach ($plugin->getVoucherTypes()->getAllVoucherTypes() as $type) {
        foreach ($type->id !== $voucherType->id && isset($type->getSiteSettings()[$source->siteId]) ? $type->getVoucherFieldLayout()->getCustomFieldElements() : [] as $element) {
            if (!$fieldType && $element->getField() instanceof PlainText) {
                [$fieldType, $layoutElement] = [$type, $element];
            }
        }
    }

    if ($fieldType) {
        $handle = $layoutElement->getField()->handle;
        $layoutElement->required = true;
        $fieldType->skuFormat = $prefix . '{slug}-{' . $handle . '}';
        $fieldType->getSiteSettings()[$source->siteId]->hasUrls = true;
        $fieldType->getSiteSettings()[$source->siteId]->uriFormat = 'generated-sku-field/{slug}';
        $form = ['typeId' => $fieldType->id, 'title' => "field {$suffix}", 'slug' => "field-{$suffix}"];

        $voucher = $save($form + ['fields' => [$handle => '']]);
        check('A voucher is refused without its required field', $voucher && in_array(array_keys($voucher->getErrors()), [[$handle], ["field:{$handle}"]], true));
        check('The form comes back with a blank SKU, not one without the field', $shownSku($voucher) === '');

        $voucher = $save($form + ['sku' => (string)$shownSku($voucher), 'fields' => [$handle => 'abc']]);
        check('The voucher then saves with the field in its SKU', $voucher === null && $storedSku($find("field {$suffix}")) === "{$prefix}field-{$suffix}-abc");

        // A copy that isn't ready to go live is saved again as disabled
        $voucher = $save(['voucherId' => $find("field {$suffix}")->id, 'title' => "field copy {$suffix}", 'slug' => ''] + $form + ['fields' => [$handle => '']], 'vouchers/duplicate');
        $copy = $find("field copy {$suffix}");
        check('A copy without its required field is saved as disabled, with a SKU', $voucher === null && $copy?->enabled === false && $storedSku($copy) === "{$prefix}field-copy-{$suffix}-");

        // The fixed SKU from earlier is taken, which mustn't stop the copy from being saved as disabled
        $fieldType->skuFormat = "{$prefix}fixed";
        $voucher = $save(['voucherId' => $find("field {$suffix}")->id, 'title' => "field taken {$suffix}", 'slug' => ''] + $form + ['fields' => [$handle => '']], 'vouchers/duplicate');
        check('A copy without its required field is saved as disabled when its SKU is taken too', $voucher === null && $find("field taken {$suffix}")?->enabled === false);
    } else {
        fwrite(STDOUT, "A required custom field: SKIPPED, as no other voucher type has a Plain Text field\n");
    }
} finally {
    [$voucherType->skuFormat, $siteSettings->hasUrls, $siteSettings->uriFormat] = $original;
    $transaction->rollBack();
    ob_end_clean();
}

exit($failures ? 1 : 0);
