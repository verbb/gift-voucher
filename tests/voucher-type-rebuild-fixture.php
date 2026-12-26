<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
// Checks rebuilding project config when a voucher type is missing a site, and that saving one still needs every site. It adds its
// own voucher type and site, so it doesn't need a multi-site install.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');

if (!$craftPath) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\db\Query;
use craft\helpers\Db;
use craft\models\Site;
use craft\services\Sites;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\models\VoucherType;
use verbb\giftvoucher\models\VoucherTypeSite;
use verbb\giftvoucher\services\VoucherTypes;
use yii\base\Event;

$failures = 0;

function check(string $name, bool $condition): void
{
    global $failures;
    $failures += $condition ? 0 : 1;
    fwrite(STDOUT, $name . ': ' . ($condition ? 'PASS' : 'FAIL') . "\n");
}

$voucherTypes = GiftVoucher::$plugin->getVoucherTypes();
$projectConfig = $app->getProjectConfig();
$sites = $app->getSites();
$suffix = bin2hex(random_bytes(4));

// This script never runs the request that saves project config, and a rebuild would write its files straight away.
// The transaction rolls back everything else. It's also rolled back if the script stops early.
$projectConfig->writeYamlAutomatically = false;
$transaction = $app->getDb()->beginTransaction();

try {
    // Returns the error's message, if there was one.
    $attempt = static function(callable $callback): ?string {
        try {
            $callback();
        } catch (Throwable $e) {
            return $e->getMessage();
        }

        return null;
    };
    // The plugin remembers its voucher types for the length of a request.
    $forgetTypes = static fn() => (fn() => $this->_voucherTypes = null)->call($voucherTypes);
    $refused = 'Tried to save a voucher type that is missing site settings';

    // Add a site the way it happens while the plugin is disabled, so no voucher type gets it.
    Event::off(Sites::class, Sites::EVENT_AFTER_SAVE_SITE, [$voucherTypes, 'afterSaveSiteHandler']);
    $primary = $sites->getPrimarySite();
    $site = new Site(['groupId' => $primary->groupId, 'name' => 'Rebuild site', 'handle' => 'gvRebuild' . $suffix, 'language' => 'en-US', 'hasUrls' => true, 'baseUrl' => 'https://rebuild.example.test/', 'primary' => false]);

    if (!$sites->saveSite($site)) {
        throw new RuntimeException(json_encode($site->getErrors()));
    }

    $siteIds = $sites->getAllSiteIds();
    // Craft lists sites in the order chosen in Settings > Sites, and the checks below compare them by ID.
    sort($siteIds);
    $settings = static fn(array $ids, string $format): array => array_combine($ids, array_map(static fn(int $id): VoucherTypeSite => new VoucherTypeSite(['siteId' => $id, 'hasUrls' => true, 'uriFormat' => "{$format}-{$id}/{slug}", 'template' => 'voucher']), $ids));
    $newType = static function(string $handle, array $siteSettings): VoucherType {
        $type = new VoucherType(['name' => $handle, 'handle' => $handle]);
        $type->setSiteSettings($siteSettings);

        return $type;
    };
    // The type's URL formats by site ID, from the table and from project config
    $rows = static fn(int $id): array => (new Query())->select(['siteId', 'uriFormat'])->from('{{%giftvoucher_vouchertypes_sites}}')->where(['voucherTypeId' => $id])->orderBy(['siteId' => SORT_ASC])->pairs();
    $config = static function(string $uid) use ($projectConfig): array {
        $formats = [];

        foreach ($projectConfig->get(VoucherTypes::CONFIG_VOUCHERTYPES_KEY . ".{$uid}.siteSettings") ?? [] as $siteUid => $siteSettings) {
            $formats[Db::idByUid('{{%sites}}', $siteUid)] = $siteSettings['uriFormat'];
        }

        ksort($formats);

        return $formats;
    };

    $handle = 'gvRebuildType' . $suffix;
    $missing = array_diff($siteIds, [$site->id]);
    check('A new type without every site is refused', $attempt(static fn() => $voucherTypes->saveVoucherType($newType($handle . 'Missing', $settings($missing, 'new')))) === $refused);
    check('It isn’t saved', !(new Query())->from('{{%giftvoucher_vouchertypes}}')->where(['handle' => $handle . 'Missing'])->exists());

    $type = $newType($handle, $settings($siteIds, 'new'));
    check('A new type with every site is saved', $attempt(static fn() => $voucherTypes->saveVoucherType($type)) === null && array_keys($rows($type->id)) == $siteIds);

    $saved = $rows($type->id);
    $type->setSiteSettings($settings($missing, 'changed'));
    check('Saving it with a site left out is refused', $attempt(static fn() => $voucherTypes->saveVoucherType($type)) === $refused);
    check('Its settings don’t change', $rows($type->id) === $saved && $config($type->uid) === $saved);

    $type->setSiteSettings($settings($siteIds, 'changed'));
    check('Saving it with every site works', $attempt(static fn() => $voucherTypes->saveVoucherType($type)) === null && $rows($type->id) !== $saved && $config($type->uid) === $rows($type->id));

    // Give the install's own types every site too, so only this test's type can be missing one.
    $ownTypes = (new Query())->select(['uid', 'id'])->from('{{%giftvoucher_vouchertypes}}')->pairs();

    foreach ($ownTypes as $id) {
        foreach (array_diff($siteIds, array_keys($rows($id))) as $siteId) {
            Db::insert('{{%giftvoucher_vouchertypes_sites}}', ['voucherTypeId' => $id, 'siteId' => $siteId, 'hasUrls' => false]);
        }
    }

    $forgetTypes();
    $rebuild = static fn(): ?string => $attempt(static fn() => $projectConfig->rebuild());
    // Whether project config has every voucher type, on the sites its rows are for
    $matches = static function() use ($projectConfig, $ownTypes, $config, $rows): bool {
        $uids = array_keys($projectConfig->get(VoucherTypes::CONFIG_VOUCHERTYPES_KEY) ?? []);

        return !array_diff(array_keys($ownTypes), $uids) && !array_filter($ownTypes, static fn($id, $uid): bool => $config($uid) !== $rows($id), ARRAY_FILTER_USE_BOTH);
    };
    check('Project config rebuilds with every type on every site', $rebuild() === null);
    check('Every type keeps every site', $matches() && array_keys($config($type->uid)) == $siteIds);

    foreach (['the new site' => $site->id, 'the primary site' => $primary->id] as $name => $siteId) {
        $kept = array_diff($siteIds, [$siteId]);
        Db::delete('{{%giftvoucher_vouchertypes_sites}}', ['voucherTypeId' => $type->id]);

        foreach ($kept as $id) {
            Db::insert('{{%giftvoucher_vouchertypes_sites}}', ['voucherTypeId' => $type->id, 'siteId' => $id, 'hasUrls' => true, 'uriFormat' => "kept-{$id}/{slug}", 'template' => 'voucher']);
        }

        $forgetTypes();
        $error = $rebuild();
        fwrite(STDOUT, $error ? "  {$error}\n" : '');
        check("Project config rebuilds when a type is missing {$name}", $error === null);
        check('The type keeps only the sites it has', array_keys($config($type->uid)) == array_values($kept) && $config($type->uid) === $rows($type->id));
        check('The other types keep every site', $matches());
    }
} finally {
    $transaction->rollBack();
}

check('Nothing is left behind', !(new Query())->from('{{%giftvoucher_vouchertypes}}')->where(['like', 'handle', $suffix])->exists() && !(new Query())->from('{{%sites}}')->where(['like', 'handle', $suffix])->exists());

exit($failures ? 1 : 0);
