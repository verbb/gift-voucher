<?php
// Run against a development Craft application with Craft Pro, Commerce and Gift Voucher installed. Every change is rolled back.
// Checks that "Save as a new gift voucher" copies everything in a voucher's fields: Matrix blocks and what's inside them, on every
// site, with the changes made on the page. Adds its own fields, entry types, voucher type and second site.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');

if (!$craftPath) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT for a development site.');
}

// Boot the web application, so the edit page's own actions run with their permissions and responses.
$_SERVER = array_merge($_SERVER, ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/admin/gift-voucher/vouchers', 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => $craftPath . '/web/index.php', 'HTTP_HOST' => 'localhost', 'SERVER_NAME' => 'localhost', 'SERVER_PORT' => '80', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'fixture']);
ob_start();
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/web.php';

use craft\base\ElementInterface;
use craft\commerce\Plugin as Commerce;
use craft\db\Query;
use craft\elements\Address;
use craft\elements\ContentBlock as ContentBlockElement;
use craft\elements\Entry;
use craft\elements\User;
use craft\fieldlayoutelements\CustomField;
use craft\fieldlayoutelements\TitleField;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\fields\Addresses;
use craft\fields\ContentBlock;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Site;
use craft\web\Request;
use craft\web\Response;
use craft\web\View;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\models\VoucherType;
use verbb\giftvoucher\models\VoucherTypeSite;

$failures = 0;

function check(string $name, bool $condition): void
{
    global $failures;
    $failures += $condition ? 0 : 1;
    fwrite(STDOUT, $name . ': ' . ($condition ? 'PASS' : 'FAIL') . "\n");
}

function saved(bool $success, object $model): void
{
    if (!$success) {
        throw new RuntimeException($model::class . ' ' . json_encode($model->getErrors()));
    }
}

if (version_compare(Commerce::getInstance()->getVersion(), '5.2.9', '<')) {
    ob_end_clean();
    fwrite(STDOUT, "Copying a voucher's blocks: SKIPPED, as Commerce before 5.2.9 doesn't save Matrix fields on vouchers\n");
    exit(0);
}

$plugin = GiftVoucher::$plugin;
// Plugins choose their console controllers when PHP runs from the command line.
$plugin->controllerNamespace = 'verbb\\giftvoucher\\controllers';
$elements = $app->getElements();
$fields = $app->getFields();
$sites = $app->getSites();
$view = $app->getView();
$suffix = bin2hex(random_bytes(4));
$hasContentBlocks = class_exists(ContentBlock::class);

$admin = User::find()->admin()->status(null)->one() ?? throw new RuntimeException('An admin was not found.');
$app->getUser()->setIdentity($admin);
$primarySite = $sites->getPrimarySite();

// This script never runs the request that writes project config, so the site, fields and types only exist in memory.
// The transaction rolls back the records the project config handlers write. It's also rolled back if the script stops early.
$app->getProjectConfig()->writeYamlAutomatically = false;
$transaction = $app->getDb()->beginTransaction();

try {
    // A second site
    $secondSite = new Site(['groupId' => $primarySite->groupId, 'name' => 'Fixture', 'handle' => 'gvSecond' . $suffix, 'language' => 'fr', 'hasUrls' => false, 'primary' => false, 'enabled' => true]);
    saved($sites->saveSite($secondSite), $secondSite);
    // Craft remembers whether there's more than one site, and the sites staff can edit.
    $app->getIsMultiSite(true);
    $app->getIsMultiSite(true, true);
    (fn() => $this->_editableSiteIds = null)->call($sites);

    // The fields. Every kind of nested content is used twice: directly on the voucher, and inside a block.
    $newField = static function(string $class, string $name, array $config = []) use ($fields, $suffix): object {
        $field = Craft::createObject(['class' => $class, 'name' => $name, 'handle' => $name . $suffix] + $config);
        saved($fields->saveField($field), $field);

        return $field;
    };
    $newLayout = static function(string $type, array $layoutElements): FieldLayout {
        $layout = new FieldLayout(['type' => $type]);
        $tab = new FieldLayoutTab(['name' => 'Content', 'layout' => $layout]);
        $tab->setElements($layoutElements);
        $layout->setTabs([$tab]);

        return $layout;
    };
    $newEntryType = static function(string $name, array $typeFields) use ($app, $newLayout, $suffix): EntryType {
        $entryType = new EntryType(['name' => $name, 'handle' => $name . $suffix, 'hasTitleField' => true]);
        $entryType->setFieldLayout($newLayout(Entry::class, [new EntryTitleField(), ...array_map(static fn($field) => new CustomField($field), $typeFields)]));
        saved($app->getEntries()->saveEntryType($entryType), $entryType);

        return $entryType;
    };
    $matrix = static fn(string $name, string $viewMode, EntryType $entryType, string $propagation = 'all') => $newField(Matrix::class, $name, ['entryTypes' => [$entryType], 'viewMode' => $viewMode, 'propagationMethod' => $propagation]);

    // `text` is different on each site, and `shared` is the same everywhere
    $text = $newField(PlainText::class, 'text', ['translationMethod' => 'site']);
    $shared = $newField(PlainText::class, 'shared');
    $leaf = $newEntryType('leaf', [$text]);
    $nested = [
        $matrix('cards', 'cards', $leaf),
        $matrix('rows', 'index', $leaf),
        $matrix('inner', 'blocks', $leaf),
        $newField(Addresses::class, 'addresses'),
    ];

    if ($hasContentBlocks) {
        $nested[] = $newField(ContentBlock::class, 'group', ['fieldLayout' => $newLayout(ContentBlockElement::class, [new CustomField($text), new CustomField($nested[0])])->getConfig()]);
    } else {
        fwrite(STDOUT, "Content Block fields need Craft 5.8: SKIPPED\n");
    }

    $blocks = $matrix('blocks', 'blocks', $newEntryType('block', [$text, $shared, ...$nested]));
    $separate = $matrix('separate', 'blocks', $leaf, 'none');
    $customFields = array_map(static fn($field) => new CustomField($field), [$text, $shared, $blocks, $separate, ...$nested]);

    $voucherType = new VoucherType(['name' => 'Fixture', 'handle' => 'gvCopy' . $suffix]);
    // A voucher type needs settings for every site
    $siteIds = $sites->getAllSiteIds();
    $voucherType->setSiteSettings(array_combine($siteIds, array_map(static fn(int $id) => new VoucherTypeSite(['siteId' => $id, 'hasUrls' => false]), $siteIds)));
    $voucherType->setFieldLayout($newLayout(Voucher::class, [new TitleField(), ...$customFields]));
    saved($plugin->getVoucherTypes()->saveVoucherType($voucherType), $voucherType);

    $store = Commerce::getInstance()->getStores()->getStoreBySiteId($primarySite->id);
    $taxCategoryId = Commerce::getInstance()->getTaxCategories()->getDefaultTaxCategory()->id;
    $shippingCategoryId = Commerce::getInstance()->getShippingCategories()->getDefaultShippingCategory($store->id)->id;
    $load = static fn(int $id, Site $site): ElementInterface => Voucher::find()->id($id)->site($site)->status(null)->one() ?? throw new RuntimeException("Voucher $id wasn’t found on $site->handle.");

    // Adds an entry to a Matrix field, with its own text on each site.
    $addEntry = static function(string $field, ElementInterface $owner, string $title, int $order = 1, bool $enabled = true) use ($blocks, $elements, $fields, $primarySite, $secondSite, $suffix): Entry {
        $matrix = $fields->getFieldByHandle($field . $suffix);
        $entry = new Entry(['fieldId' => $matrix->id, 'typeId' => $matrix->getEntryTypes()[0]->id, 'siteId' => $owner->siteId, 'title' => $title, 'enabled' => $enabled]);
        $entry->setPrimaryOwner($owner);
        $entry->setOwner($owner);
        $entry->setSortOrder($order);

        // Its own site first, then the other one if the field shares its entries
        foreach ([$owner->siteId, $owner->siteId === $primarySite->id ? $secondSite->id : $primarySite->id] as $siteId) {
            $entry = $entry->id ? Entry::find()->id($entry->id)->siteId($siteId)->status(null)->one() : $entry;

            if ($entry) {
                $entry->setFieldValue('text' . $suffix, $title . ($siteId === $primarySite->id ? ' first' : ' second'));

                if ($matrix->id === $blocks->id) {
                    $entry->setFieldValue('shared' . $suffix, "$title shared");
                }

                saved($elements->saveElement($entry), $entry);
            }
        }

        return Entry::find()->fieldId($matrix->id)->owner($owner)->title($title)->status(null)->one();
    };
    // Adds one of everything to an element
    $fill = static function(ElementInterface $owner, string $prefix) use ($addEntry, $elements, $fields, $hasContentBlocks, $load, $secondSite, $suffix): void {
        $addEntry('cards', $owner, "$prefix card 1");
        $addEntry('cards', $owner, "$prefix card 2", 2);
        $addEntry('rows', $owner, "$prefix row");
        $addEntry('inner', $owner, "$prefix inner 1");
        $addEntry('inner', $owner, "$prefix inner 2", 2);
        $address = new Address(['title' => "$prefix address", 'countryCode' => 'AU', 'addressLine1' => '1 Test St', 'locality' => 'Melbourne', 'administrativeArea' => 'VIC', 'postalCode' => '3000', 'fieldId' => $fields->getFieldByHandle('addresses' . $suffix)->id]);
        $address->setPrimaryOwner($owner);
        $address->setOwner($owner);
        $address->setSortOrder(1);
        saved($elements->saveElement($address), $address);

        if ($hasContentBlocks) {
            $other = $owner instanceof Voucher ? $load($owner->id, $secondSite) : Entry::find()->id($owner->id)->site($secondSite)->status(null)->one();

            foreach (['first' => $elements->getElementById($owner->id, $owner::class, $owner->siteId), 'second' => $other] as $label => $element) {
                $element->setFieldValue('group' . $suffix, ['fields' => ['text' . $suffix => "$prefix group $label"]]);
                saved($elements->saveElement($element), $element);
            }

            $addEntry('cards', $elements->getElementById($owner->id, $owner::class, $owner->siteId)->getFieldValue('group' . $suffix), "$prefix group card");
        }
    };
    $newVoucher = static function() use ($addEntry, $elements, $fill, $load, $primarySite, $secondSite, $shippingCategoryId, $suffix, $taxCategoryId, $voucherType): Voucher {
        $sku = 'COPY-' . bin2hex(random_bytes(4));
        $voucher = new Voucher(['typeId' => $voucherType->id, 'siteId' => $primarySite->id, 'title' => 'Original', 'slug' => strtolower($sku), 'sku' => $sku, 'price' => 50.0, 'customAmount' => 0.0, 'enabled' => true, 'postDate' => new DateTime('-1 day'), 'taxCategoryId' => $taxCategoryId, 'shippingCategoryId' => $shippingCategoryId]);
        $voucher->setFieldValue('text' . $suffix, 'top first');
        $voucher->setFieldValue('shared' . $suffix, 'top shared');
        saved($elements->saveElement($voucher), $voucher);
        $other = $load($voucher->id, $secondSite);
        $other->setFieldValue('text' . $suffix, 'top second');
        saved($elements->saveElement($other), $other);
        $voucher = $load($voucher->id, $primarySite);

        $fill($voucher, 'Top');
        $fill($addEntry('blocks', $voucher, 'A'), 'A');
        $addEntry('cards', $addEntry('blocks', $voucher, 'B', 2), 'B card');
        $addEntry('cards', $addEntry('blocks', $voucher, 'C', 3, false), 'C card');

        foreach ([$primarySite, $secondSite] as $site) {
            $addEntry('separate', $load($voucher->id, $site), "Only on $site->handle");
        }

        return $load($voucher->id, $primarySite);
    };

    // Everything in an element's fields, with nested elements in order. Entries that are still drafts are left out, as they are on the site.
    $content = static function(ElementInterface $element, bool $withIds = false) use (&$content, $suffix): array {
        $values = [];

        foreach ($element->getFieldLayout()->getCustomFields() as $field) {
            $value = $element->getFieldValue($field->handle);
            $name = substr($field->handle, 0, -strlen($suffix));
            $describe = static fn($nested): array => array_filter(['id' => $withIds ? "$nested->id $nested->uid" : null, 'title' => $nested->title, 'on' => $nested->enabled ? 'yes' : 'no']) + ($nested instanceof Address ? ['line' => $nested->addressLine1] : $content($nested, $withIds));
            $values[$name] = match (true) {
                $field instanceof Matrix, $field instanceof Addresses => array_map($describe, (clone $value)->status(null)->all()),
                $field instanceof ContentBlock => $describe($value),
                default => $value,
            };
        }

        return $values;
    };
    $onBothSites = static fn(int $id, bool $withIds = false): array => ['first' => $content($load($id, $primarySite), $withIds), 'second' => $content($load($id, $secondSite), $withIds)];
    // Compares two vouchers, and prints the lines that differ
    $same = static function(array $expected, array $actual): bool {
        $lines = static fn(array $value): array => explode("\n", json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        if ($expected !== $actual) {
            fwrite(STDOUT, '  Sites that differ: ' . implode(', ', array_keys(array_filter($expected, static fn($value, $key): bool => $value !== $actual[$key], ARRAY_FILTER_USE_BOTH))) . "\n");
            fwrite(STDOUT, '  Missing: ' . implode(' ', array_map(trim(...), array_slice(array_diff($lines($expected), $lines($actual)), 0, 12))) . "\n");
            fwrite(STDOUT, '  Added: ' . implode(' ', array_map(trim(...), array_slice(array_diff($lines($actual), $lines($expected)), 0, 12))) . "\n");
            fwrite(STDOUT, '  Blocks: ' . json_encode(array_map(static fn(array $site): array => array_column($site['blocks'], 'on', 'title'), [$expected['first'], $expected['second'], $actual['first'], $actual['second']])) . "\n");
        }

        return $expected === $actual;
    };

    $newRequest = static function(array $body = []) use ($app, $admin, $sites): void {
        $request = new Request(['cookieValidationKey' => 'fixture', 'enableCsrfValidation' => false, 'isConsoleRequest' => false]);
        $request->setIsCpRequest(true);
        $request->getHeaders()->set('Accept', 'application/json');
        $request->getHeaders()->set('X-Http-Method-Override', 'POST');
        $request->setBodyParams($body);
        $app->set('request', $request);
        $app->set('response', new Response());
        $app->getUser()->setIdentity($admin);
        (fn() => $this->_editableSiteIds = null)->call($sites);
    };
    // The values a browser would post from some of the control panel's HTML
    $posted = static function(string $html): array {
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="utf-8"?><form>' . $html . '</form>');
        $pairs = [];

        foreach ((new DOMXPath($document))->query('//input[@name] | //textarea[@name] | //select[@name]') as $input) {
            if ($input->hasAttribute('disabled') || (in_array($input->getAttribute('type'), ['checkbox', 'radio'], true) && !$input->hasAttribute('checked'))) {
                continue;
            }

            $pairs[] = urlencode($input->getAttribute('name')) . '=' . urlencode($input->nodeName === 'textarea' ? $input->textContent : $input->getAttribute('value'));
        }

        parse_str(implode('&', $pairs), $values);

        return $values;
    };
    // What the edit page posts for a voucher
    $form = static function(Voucher $voucher) use ($newRequest, $posted, $view): array {
        $newRequest();
        $view->setTemplateMode(View::TEMPLATE_MODE_CP);

        return $posted($voucher->getFieldLayout()->createForm($voucher)->render()) + [
            'voucherId' => $voucher->id,
            'siteId' => $voucher->siteId,
            'slug' => $voucher->slug,
            'sku' => 'COPY-' . bin2hex(random_bytes(4)),
            'price' => '50',
            'enabled' => '1',
            'enabledForSite' => '1',
            'promotable' => '1',
            'availableForPurchase' => '1',
            'taxCategoryId' => $voucher->taxCategoryId,
            'shippingCategoryId' => $voucher->shippingCategoryId,
        ];
    };
    // Posts to one of the edit page's actions, and returns the response.
    $post = static function(string $action, array $body) use ($app, $newRequest, $plugin): array {
        $newRequest($body);

        try {
            return $plugin->runAction('vouchers/' . $action)->data;
        } finally {
            $app->controller = null;
        }
    };
    // Finds a posted block by its title, and returns its UID.
    $uid = static function(array $value, string $title): string {
        foreach ($value['entries'] as $key => $entry) {
            if ($entry['title'] === $title) {
                return substr($key, 4);
            }
        }

        throw new RuntimeException("$title isn’t on the page.");
    };
    // Adds a block the way the page does, which saves an empty entry as a draft and adds its inputs to the form.
    $addBlock = static function(array &$body, string $field, ElementInterface $owner, string $namespace, string $title) use ($app, $fields, $newRequest, $posted, $suffix): void {
        $matrix = $fields->getFieldByHandle($field . $suffix);
        $newRequest(['fieldId' => $matrix->id, 'entryTypeId' => $matrix->getEntryTypes()[0]->id, 'ownerId' => $owner->id, 'ownerElementType' => $owner::class, 'siteId' => $owner->siteId, 'namespace' => $namespace]);
        $added = $posted($app->runAction('matrix/create-entry')->data['blockHtml']);
        $app->controller = null;
        array_walk_recursive($added, static function(&$value, $key) use ($suffix, $title): void {
            $value = ['title' => $title, 'text' . $suffix => "$title text", 'shared' . $suffix => "$title shared"][$key] ?? $value;
        });
        // Keys such as `sortOrder` are lists, so they're added to rather than replaced
        $merge = static function(array $form, array $added) use (&$merge): array {
            foreach ($added as $key => $value) {
                if ($key === 'sortOrder') {
                    $form[$key] = [...($form[$key] ?? []), ...$value];
                } else {
                    $form[$key] = is_array($value) && is_array($form[$key] ?? null) ? $merge($form[$key], $value) : $value;
                }
            }

            return $form;
        };
        $body = $merge($body, $added);
    };
    $newest = static fn(): int => (int)(new Query())->from('{{%elements}}')->max('[[id]]');

    // Nothing changed on the page
    $original = $newVoucher();
    $before = $onBothSites($original->id, true);
    $expected = $onBothSites($original->id);
    $body = $form($original);
    check('The page has the blocks but not the cards inside them', isset($body['fields']['blocks' . $suffix]['entries']) && count($body['fields']['blocks' . $suffix]['sortOrder']) === 3 && !str_contains(json_encode($body), 'A card'));
    $data = $post('duplicate', ['title' => 'Copy'] + $body);
    check('A copy with nothing changed is saved', $data['success'] && $data['id'] !== $original->id && $load($data['id'], $primarySite)->title === 'Copy');
    check('It has everything the original has, on both sites', $same($expected, $onBothSites($data['id'])));
    check('Its blocks have their own UIDs', !array_intersect(...array_map(static fn(int $id): array => array_map(static fn(Entry $entry): string => $entry->uid, $load($id, $primarySite)->getFieldValue('blocks' . $suffix)->status(null)->all()), [$original->id, $data['id']])));
    check('The original hasn’t changed', $same($before, $onBothSites($original->id, true)));

    $data = $post('duplicate', ['title' => 'Copy of the copy'] + $form($load($data['id'], $primarySite)));
    check('A copy of the copy has everything too', $data['success'] && $same($expected, $onBothSites($data['id'])));

    $data = $post('duplicate', $form($load($original->id, $secondSite)));
    check('A copy from the second site’s page has everything, on both sites', $data['success'] && $same($expected, $onBothSites($data['id'])));

    $data = $post('duplicate', ['sku' => $original->sku] + $form($original));
    check('A copy with the original’s SKU has everything', $data['success'] && $same($expected, $onBothSites($data['id'])));

    // A page that's refused, then corrected
    $count = $newest();
    $data = $post('duplicate', ['title' => ''] + $form($original));
    check('A copy without a title is refused, and nothing is saved', !$data['success'] && isset($data['errors']['title']) && $newest() === $count);
    $data = $post('duplicate', $form($original));
    check('Copying it again with a title copies everything', $data['success'] && $same($expected, $onBothSites($data['id'])));
    check('The original still hasn’t changed', $same($before, $onBothSites($original->id, true)));

    // Changes made on the page. A copy should hold the same as another voucher that had the same changes saved.
    $changes = [
        'text' => static function(array $body) use ($hasContentBlocks, $suffix, $uid): array {
            $body['fields']['text' . $suffix] = 'top changed';
            $body['fields']['shared' . $suffix] = 'top shared changed';
            $blocks = &$body['fields']['blocks' . $suffix];
            $block = &$blocks['entries']['uid:' . $uid($blocks, 'A')];
            $block['title'] = 'A renamed';
            $block['fields']['text' . $suffix] = 'A changed';
            $block['fields']['shared' . $suffix] = 'A shared changed';
            $inner = &$block['fields']['inner' . $suffix];
            $inner['entries']['uid:' . $uid($inner, 'A inner 1')]['fields']['text' . $suffix] = 'A inner changed';

            if ($hasContentBlocks) {
                $body['fields']['group' . $suffix]['fields']['text' . $suffix] = 'top group changed';
                $block['fields']['group' . $suffix]['fields']['text' . $suffix] = 'A group changed';
            }

            return $body;
        },
        'new blocks' => static function(array $body, Voucher $voucher) use ($addBlock, $elements, $suffix, $uid): array {
            $blockUid = $uid($body['fields']['blocks' . $suffix], 'A');
            $addBlock($body, 'inner', $elements->getElementByUid($blockUid, Entry::class, $voucher->siteId), "fields[blocks$suffix][entries][uid:$blockUid][fields]", 'New inside A');
            $addBlock($body, 'blocks', $voucher, 'fields', 'New 1');
            $addBlock($body, 'blocks', $voucher, 'fields', 'New 2');

            return $body;
        },
        'removed, moved, turned off and turned on blocks' => static function(array $body) use ($suffix, $uid): array {
            $blocks = &$body['fields']['blocks' . $suffix];
            [$a, $b, $c] = [$uid($blocks, 'A'), $uid($blocks, 'B'), $uid($blocks, 'C')];
            $inner = &$blocks['entries']["uid:$a"]['fields']['inner' . $suffix];
            $removed = $uid($inner, 'A inner 1');
            unset($blocks['entries']["uid:$b"], $inner['entries']["uid:$removed"]);
            $inner['sortOrder'] = array_values(array_diff($inner['sortOrder'], [$removed]));
            $blocks['entries']["uid:$a"]['enabled'] = '';
            $blocks['entries']["uid:$c"]['enabled'] = '1';
            $blocks['sortOrder'] = [$c, $a];

            return $body;
        },
    ];

    // Whether the other voucher has the changes, so the comparison means something
    $hasChanges = static function(string $label, array $content) use ($hasContentBlocks): bool {
        $json = json_encode($content);
        $words = [
            'text' => ['top changed', 'top shared changed', 'A renamed', 'A changed', 'A shared changed', 'A inner changed', ...($hasContentBlocks ? ['top group changed', 'A group changed'] : [])],
            'new blocks' => ['New inside A text', 'New 1 text', 'New 1 shared', 'New 2 text'],
        ][$label] ?? [];

        return array_filter($words, static fn(string $word): bool => !str_contains($json, $word)) === [] && ($words || array_column($content['blocks'], 'on', 'title') === ['C' => 'yes', 'A' => 'no'] && !str_contains($json, 'A inner 1'));
    };

    foreach ($changes as $label => $change) {
        foreach (['first' => $primarySite, 'second' => $secondSite] as $siteLabel => $site) {
            $saved = $newVoucher();
            $voucher = $load($saved->id, $site);
            $data = $post('save', $change($form($voucher), $voucher));
            $expected = $onBothSites($saved->id);
            check("Saving the changes to a voucher from the {$siteLabel} site’s page works ($label)", $data['success'] && $hasChanges($label, $expected[$siteLabel]));

            $voucher = $newVoucher();
            $body = $change($form($load($voucher->id, $site)), $load($voucher->id, $site));
            // Adding a block on the page saves a draft of it, which Craft 5.2 shows with the others. So this comes after the changes.
            $before = $onBothSites($voucher->id, true);
            $data = $post('duplicate', $body);
            check("A copy from the {$siteLabel} site’s page has its changes ($label), and everything else", $data['success'] && $data['id'] !== $voucher->id && $same($expected, $onBothSites($data['id'])));
            check("The voucher it was copied from doesn’t have the changes ($label)", $same($before, $onBothSites($voucher->id, true)));
        }
    }
} catch (Throwable $e) {
    // Craft's own error page lists the request's cookies and environment, so only show the message.
    $failures++;

    for (; $e; $e = $e->getPrevious()) {
        fwrite(STDOUT, $e::class . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n");
    }
} finally {
    $app->controller = null;
    $transaction->rollBack();
    ob_end_clean();
}

// The connection only sees the rows from before the test once it's rolled back.
$left = static fn(string $table): bool => (new Query())->from($table)->where(['like', 'handle', $suffix])->exists();
check('Nothing is left behind', !$left('{{%sites}}') && !$left('{{%fields}}') && !$left('{{%entrytypes}}') && !$left('{{%giftvoucher_vouchertypes}}'));

exit($failures ? 1 : 0);
