<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
// Checks adding a site when a voucher type isn't enabled for the primary site. It adds its own voucher types and sites, so it
// doesn't need a multi-site install.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');

if (!$craftPath) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\db\Query;
use craft\fieldlayoutelements\TitleField;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\models\Site;
use craft\queue\jobs\ResaveElements;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\services\VoucherTypes;
use yii\queue\PushEvent;
use yii\queue\Queue;

$failures = 0;

function check(string $name, bool $condition): void
{
    global $failures;
    $failures += $condition ? 0 : 1;
    fwrite(STDOUT, $name . ': ' . ($condition ? 'PASS' : 'FAIL') . "\n");
}

$sites = $app->getSites();
$projectConfig = $app->getProjectConfig();
$suffix = bin2hex(random_bytes(4));

// This script never runs the request that writes project config, so the sites and voucher types only exist in memory.
// The transaction rolls back the records the project config handlers write. It's also rolled back if the script stops early.
$projectConfig->writeYamlAutomatically = false;
$transaction = $app->getDb()->beginTransaction();

// Dev mode turns PHP warnings into exceptions. Do the same here, so the result doesn't depend on the site's dev mode.
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
set_error_handler(static function(int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }

    throw new ErrorException($message, 0, $severity, $file, $line);
});

try {
    $newSite = static fn(string $name, bool $primary = false): Site => new Site(['groupId' => $sites->getPrimarySite()->groupId, 'name' => $name, 'handle' => 'gv' . $name . $suffix, 'language' => 'en-US', 'hasUrls' => true, 'baseUrl' => 'https://' . strtolower($name) . '.example.test/', 'primary' => $primary]);
    // Craft only passes each change on once in a request. Adding a site is always a request of its own.
    $newRequest = static fn() => (fn() => (fn() => $this->parsedChanges = [])->call($this->getCurrentWorkingConfig()))->call($projectConfig);
    // Returns the error, if there was one.
    $addSite = static function(Site $site) use ($sites, $newRequest): ?Throwable {
        $newRequest();

        try {
            return $sites->saveSite($site) ? null : new RuntimeException(json_encode($site->getErrors()));
        } catch (Throwable $e) {
            fwrite(STDOUT, '  ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n");

            return $e;
        }
    };

    $oldPrimary = $sites->getPrimarySite();
    $other = $newSite('Other');

    if ($error = $addSite($other)) {
        throw new RuntimeException('Unable to add the other site, before the test’s voucher types were made.', 0, $error);
    }

    // The control panel's form always includes every site, so this uses project config, as a deployed change does.
    $addType = static function(string $name, array $siteUids) use ($projectConfig, $suffix): string {
        $uid = StringHelper::UUID();
        $siteSettings = [];

        foreach ($siteUids as $key => $siteUid) {
            $siteSettings[$siteUid] = ['hasUrls' => true, 'uriFormat' => "gv-{$name}-{$key}/{slug}", 'template' => "gv-{$name}-{$key}"];
        }

        $projectConfig->set(VoucherTypes::CONFIG_VOUCHERTYPES_KEY . '.' . $uid, [
            'name' => "New site {$name} {$suffix}",
            'handle' => "gvNewSite{$name}{$suffix}",
            'skuFormat' => '',
            'descriptionFormat' => '{title}',
            'siteSettings' => $siteSettings,
            'voucherFieldLayouts' => [StringHelper::UUID() => ['tabs' => [['name' => 'Content', 'uid' => StringHelper::UUID(), 'elements' => [['type' => TitleField::class, 'uid' => StringHelper::UUID()]]]]]],
        ]);

        return $uid;
    };
    $everySite = ['primary' => $oldPrimary->uid, 'other' => $other->uid];
    $first = $addType('First', $everySite);
    $limited = $addType('Limited', ['other' => $other->uid]);
    $noSites = $addType('NoSites', ['other' => $other->uid]);
    $last = $addType('Last', $everySite);
    // Deleting a type's only site leaves its config without any site settings. Its row stays until Craft purges the site, so remove that too.
    $newRequest();
    $projectConfig->remove(VoucherTypes::CONFIG_VOUCHERTYPES_KEY . ".{$noSites}.siteSettings");
    Db::delete('{{%giftvoucher_vouchertypes_sites}}', ['voucherTypeId' => Db::idByUid('{{%giftvoucher_vouchertypes}}', $noSites)]);

    $config = static fn(string $uid): array => $projectConfig->get(VoucherTypes::CONFIG_VOUCHERTYPES_KEY . ".{$uid}.siteSettings") ?? [];
    $rows = static fn(string $uid): array => (new Query())
        ->select(['sites.uid', 'typeSites.hasUrls', 'typeSites.uriFormat', 'typeSites.template'])
        ->from(['typeSites' => '{{%giftvoucher_vouchertypes_sites}}'])
        ->innerJoin(['types' => '{{%giftvoucher_vouchertypes}}'], '[[types.id]] = [[typeSites.voucherTypeId]]')
        ->innerJoin(['sites' => '{{%sites}}'], '[[sites.id]] = [[typeSites.siteId]]')
        ->where(['types.uid' => $uid])
        ->orderBy(['sites.uid' => SORT_ASC])
        ->all();
    // Whether the type has the site in project config and in the table, with the settings it had on the old primary site
    $copied = static function(string $uid, Site $site) use ($config, $rows, $oldPrimary): bool {
        $settings = $config($uid);
        $table = array_column($rows($uid), 'uriFormat', 'uid');

        return isset($settings[$site->uid], $table[$site->uid]) && $settings[$site->uid] == $settings[$oldPrimary->uid] && $table[$site->uid] === $settings[$oldPrimary->uid]['uriFormat'];
    };

    // Collect the jobs instead of reading the queue table, which stores them differently on PostgreSQL.
    $jobs = [];
    $app->getQueue()->on(Queue::EVENT_AFTER_PUSH, static function(PushEvent $event) use (&$jobs): void {
        if ($event->job instanceof ResaveElements && $event->job->elementType === Voucher::class) {
            $jobs[] = $event->job->criteria['siteId'] ?? null;
        }
    });

    $mine = [$first, $limited, $noSites, $last];
    check('The limited type is between two that are on the primary site', array_values(array_intersect(array_keys($projectConfig->get(VoucherTypes::CONFIG_VOUCHERTYPES_KEY)), $mine)) === $mine);
    check('The limited type isn’t on the primary site', array_keys($config($limited)) === [$other->uid] && array_column($rows($limited), 'uid') === [$other->uid]);
    check('Another type has no site settings at all', !isset($projectConfig->get(VoucherTypes::CONFIG_VOUCHERTYPES_KEY . ".{$noSites}")['siteSettings']) && !$rows($noSites));
    $before = [$config($limited), $rows($limited)];

    $added = $newSite('Added');
    check('A site can be added', $addSite($added) === null);
    check('The site is in project config', $projectConfig->get("sites.{$added->uid}.handle") === $added->handle);
    check('The type before the limited one is copied to it', $copied($first, $added));
    check('The type after the limited one is copied to it', $copied($last, $added));
    check('The limited type doesn’t change', [$config($limited), $rows($limited)] === $before);
    check('The type with no sites doesn’t change', !$config($noSites) && !$rows($noSites));
    check('Vouchers are resaved for it', $jobs === [$oldPrimary->id]);

    $jobs = [];
    $newPrimary = $newSite('Primary', true);
    check('A new primary site can be added', $addSite($newPrimary) === null);
    check('It’s the primary site', $sites->getPrimarySite()->uid === $newPrimary->uid);
    check('Types are copied to it from the old primary site', $copied($first, $newPrimary) && $copied($last, $newPrimary));
    check('The limited type still doesn’t change', [$config($limited), $rows($limited)] === $before);
    check('Vouchers are resaved from the old primary site', $jobs === [$oldPrimary->id]);
} finally {
    $transaction->rollBack();
}

// The connection only sees the rows from before the test once it's rolled back.
check('Nothing is left behind', !(new Query())->from('{{%giftvoucher_vouchertypes}}')->where(['like', 'handle', $suffix])->exists() && !(new Query())->from('{{%sites}}')->where(['like', 'handle', $suffix])->exists());

exit($failures ? 1 : 0);
