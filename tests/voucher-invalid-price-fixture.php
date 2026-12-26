<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// Posts the voucher form with prices that aren't numbers, and checks that it comes back with what was entered. A failed
// "Save as a new gift voucher" comes back as the original voucher's form, with only the price that was entered.
// New vouchers use the configured voucher's type, whose field layout must have no required fields. The preview checks need
// the type to have URLs.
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
use craft\elements\User;
use craft\helpers\App;
use craft\web\Request;
use craft\web\Response;
use craft\web\TemplateResponseBehavior;
use craft\web\View;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Voucher;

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
$useLocale = static function(string $localeId) use ($app): void {
    $locale = $app->getI18n()->getLocaleById($localeId);
    $app->set('formattingLocale', $locale);
    $app->set('formatter', $locale->getFormatter());
};
$load = static fn(int $id): Voucher => Voucher::find()->id($id)->siteId($source->siteId)->status(null)->one();
$find = static fn(string $title): array => Voucher::find()->title($title)->siteId($source->siteId)->status(null)->all();

// Posts the form to one of the plugin's actions, and returns the action's response.
$post = static function(string $action, array $body) use ($admin, $app, $plugin, $source, $suffix): mixed {
    $request = new Request(['cookieValidationKey' => 'fixture', 'enableCsrfValidation' => false, 'isConsoleRequest' => false]);
    $request->setIsCpRequest(true);
    $request->getHeaders()->set('X-Http-Method-Override', 'POST');
    $request->setBodyParams($body + [
        'typeId' => $source->typeId,
        'siteId' => $source->siteId,
        'slug' => 'invalid-price-' . $suffix,
        'sku' => 'INVALID-PRICE-' . $suffix,
        'enabled' => '1',
        'enabledForSite' => '1',
        'customAmount' => '',
        'promotable' => '1',
        'availableForPurchase' => '1',
        'taxCategoryId' => $source->taxCategoryId,
        'shippingCategoryId' => $source->shippingCategoryId,
    ]);

    $app->set('request', $request);
    $app->set('response', new Response());
    $app->set('view', App::viewConfig());
    // Commerce only adds its filters to the view it started with.
    $app->getView()->registerTwigExtension(new CommerceExtension());
    $app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
    $app->getUser()->setIdentity($admin);
    // Craft caches the user's sites for the length of a request.
    (fn() => $this->_editableSiteIds = null)->call($app->getSites());
    $app->getUrlManager()->setRouteParams([], false);

    return $plugin->runAction($action, []);
};
// Returns null once saved, or the voucher the form is shown again with.
$save = static fn(array $body, string $action = 'vouchers/save'): ?Voucher => $post($action, $body) ? null : $app->getUrlManager()->getRouteParams()['voucher'];
$form = static function(Voucher $voucher) use ($app): DOMDocument {
    $html = $app->getView()->renderString("{% import 'gift-voucher/vouchers/_fields' as fields %}{{ fields.generalFields(voucher) }}", ['voucher' => $voucher], View::TEMPLATE_MODE_CP);
    $document = new DOMDocument();
    @$document->loadHTML('<?xml encoding="utf-8"?><form>' . $html . '</form>');

    return $document;
};
// An input's value in the form.
$input = static function(Voucher $voucher, string $name) use ($form): ?string {
    foreach ($form($voucher)->getElementsByTagName('input') as $element) {
        if ($element->getAttribute('name') === $name) {
            return $element->getAttribute('value');
        }
    }

    return null;
};
$priceIsHidden = static fn(Voucher $voucher): bool => in_array('hidden', explode(' ', $form($voucher)->getElementById('price-field')->getAttribute('class')), true);
$error = ['price' => ['Enter a valid amount.']];
$voucherType = $source->getType();
$originalSkuFormat = $voucherType->skuFormat;
$transaction = $app->getDb()->beginTransaction();

try {
    $useLocale('en-US');

    // New vouchers
    foreach (['$50', '50 AUD', '1 000', 'abc', '1e999'] as $price) {
        $voucher = $save(['title' => 'New ' . $suffix, 'price' => $price]);
        check("A new voucher priced \"{$price}\" is refused, with one clear error on Price", $voucher?->getErrors() === $error);
        check("The form comes back with \"{$price}\"", $voucher && $input($voucher, 'price') === $price && $voucher->title === 'New ' . $suffix);
    }

    $voucher = $save(['title' => 'New ' . $suffix, 'price' => '$50', 'enabled' => '']);
    check('A disabled voucher is refused in the same way', $voucher?->getErrors() === $error);

    $voucher = $save(['title' => '', 'price' => '$50']);
    check('Other errors are reported at the same time', $voucher && $voucher->hasErrors('title') && $voucher->getErrors('price') === $error['price']);
    check('None of them were saved', $find('New ' . $suffix) === []);

    check('The corrected voucher saves', $save(['title' => 'New ' . $suffix, 'price' => '1,250.50']) === null);
    $saved = $find('New ' . $suffix)[0];
    check('The corrected price is stored', $saved->price === 1250.5 && $input($saved, 'price') === '1,250.5');

    // The edit page
    $voucher = $save(['voucherId' => $saved->id, 'title' => 'Edited ' . $suffix, 'sku' => '', 'price' => '$50']);
    check('An existing voucher is refused, with its error on Price', $voucher?->getErrors('price') === $error['price']);
    check('The form comes back with everything that was entered', $voucher && $input($voucher, 'price') === '$50' && $voucher->title === 'Edited ' . $suffix);
    check('The stored voucher is unchanged', $load($saved->id)->price === 1250.5 && $load($saved->id)->title === 'New ' . $suffix);

    // SKUs filled in from the voucher type's format, which is only changed in memory
    $voucherType->skuFormat = '{title}';
    $generated = ['title' => 'GENERATED-' . $suffix, 'slug' => 'invalid-price-generated-' . $suffix, 'sku' => ''];
    $voucher = $save($generated + ['price' => '$50']);
    check('A blank SKU stays blank, to be filled in with the right values', $voucher?->getErrors() === $error && $input($voucher, 'sku') === '');
    check('The corrected voucher gets its generated SKU', $save($generated + ['price' => '50']) === null && $find($generated['title'])[0]->sku === $generated['title']);

    $voucher = $save(['slug' => $generated['slug'] . '-2'] + $generated + ['price' => '50']);
    check('A generated SKU that’s taken stays in the form, beside its error', $voucher && $voucher->hasErrors('sku') && $input($voucher, 'sku') === $generated['title']);
    $voucherType->skuFormat = $originalSkuFormat;

    // Save as a new gift voucher
    $copy = ['voucherId' => $saved->id, 'title' => 'Copy ' . $suffix, 'slug' => 'invalid-price-copy-' . $suffix, 'sku' => 'INVALID-PRICE-COPY-' . $suffix];
    $voucher = $save($copy + ['price' => '$75'], 'vouchers/duplicate');
    check('Saving as a new voucher is refused, with its error on Price', $voucher?->getErrors() === $error);
    check('The form comes back with the price that was entered', $voucher && $input($voucher, 'price') === '$75');
    check('Everything else in the form is the original voucher’s', $voucher?->id === $saved->id && $voucher->title === $saved->title && $voucher->slug === $saved->slug && $input($voucher, 'sku') === $saved->sku);
    check('No copy is left behind and the original is unchanged', $find($copy['title']) === [] && $load($saved->id)->price === 1250.5 && $load($saved->id)->title === $saved->title);

    // Correcting only the price and choosing Save, instead of Save as a new gift voucher
    check('The form that came back saves', $voucher && $save(['voucherId' => $voucher->id, 'title' => $voucher->title, 'slug' => $voucher->slug, 'sku' => $input($voucher, 'sku'), 'price' => '75']) === null);
    $original = $load($saved->id);
    check('The original keeps its own title, slug and SKU', $original->title === $saved->title && $original->slug === $saved->slug && $original->sku === $saved->sku && $original->price === 75.0);

    $voucher = $save(['title' => ''] + $copy + ['price' => '80'], 'vouchers/duplicate');
    check('With a valid price, a copy refused for something else shows the original’s price', $voucher && $voucher->hasErrors('title') && $input($voucher, 'price') === '75');

    $voucher = $save(['title' => ''] + $copy + ['price' => '$50', 'customAmount' => '1'], 'vouchers/duplicate');
    check('Text in a hidden Price field doesn’t replace the original’s price', $voucher && $voucher->hasErrors('title') && !$voucher->hasErrors('price') && $input($voucher, 'price') === '75');
    check('The corrected copy saves', $save($copy + ['price' => '80'], 'vouchers/duplicate') === null && $find($copy['title'])[0]->price === 80.0);

    // Custom amounts
    $custom = ['title' => 'Custom ' . $suffix, 'slug' => 'invalid-price-custom-' . $suffix, 'sku' => 'INVALID-PRICE-CUSTOM-' . $suffix, 'customAmount' => '1', 'price' => '$50'];
    check('The hidden Price field doesn’t stop a custom amount voucher from saving', $save($custom) === null && $find($custom['title'])[0]->price === 0.0);

    $customVoucher = $find($custom['title'])[0];
    $voucher = $save(['voucherId' => $customVoucher->id, 'title' => 'Custom copy ' . $suffix, 'slug' => $custom['slug'] . '-copy', 'sku' => $custom['sku'] . '-COPY', 'price' => '$75'], 'vouchers/duplicate');
    check('A custom amount voucher’s Price field is hidden', $priceIsHidden($customVoucher));
    check('It’s shown when a copy with a set price is refused, so its error can be seen', $voucher?->getErrors() === $error && $voucher->customAmount && !$priceIsHidden($voucher) && $input($voucher, 'price') === '$75');

    // Live Preview
    if ($source->getType()->getSiteSettings()[$source->siteId]->hasUrls) {
        $language = $app->language;

        foreach (['60' => 60.0, '$50' => 0.0] as $price => $shown) {
            $response = $post('vouchers-preview/preview-voucher', ['voucherId' => $saved->id, 'title' => 'New ' . $suffix, 'price' => (string)$price]);
            check("A preview of a voucher priced \"{$price}\" shows {$shown}", $response->getBehavior(TemplateResponseBehavior::NAME)->variables['voucher']->price === $shown);
        }

        // A preview switches to its site's language
        $app->language = $language;
    } else {
        fwrite(STDOUT, "Live Preview: SKIPPED, as the voucher type has no URLs\n");
    }

    // Number formats with a decimal comma, that separate thousands with a no-break space. An ordinary space is refused.
    foreach (['fr-FR' => ['1000,50', 1000.5], 'sv-SE' => ['12000,5', 12000.5]] as $localeId => [$price, $stored]) {
        $useLocale($localeId);
        check("\"{$price}\" is read as {$stored} in {$localeId}", $save(['voucherId' => $saved->id, 'title' => 'New ' . $suffix, 'price' => $price]) === null && $load($saved->id)->price === $stored);

        $shown = $input($load($saved->id), 'price');
        check("An unchanged price saves again in {$localeId}", $save(['voucherId' => $saved->id, 'title' => 'New ' . $suffix, 'price' => $shown]) === null && $load($saved->id)->price === $stored);

        foreach (['1 000', '1 000,50', '50 €'] as $price) {
            $voucher = $save(['voucherId' => $saved->id, 'title' => 'New ' . $suffix, 'price' => $price]);
            check("\"{$price}\" is refused in {$localeId}", $voucher?->getErrors('price') === $error['price'] && $input($voucher, 'price') === $price);
        }
    }
} finally {
    $voucherType->skuFormat = $originalSkuFormat;
    $transaction->rollBack();
    ob_end_clean();
}

exit($failures ? 1 : 0);
