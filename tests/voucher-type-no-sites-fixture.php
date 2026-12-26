<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
// Checks applying project config for a voucher type with no sites, which is what's left when its only site has been deleted on
// another install. It adds its own voucher types, and doesn't need a multi-site install.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');

if (!$craftPath) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\db\Query;
use craft\helpers\StringHelper;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\models\VoucherType;
use verbb\giftvoucher\models\VoucherTypeSite;
use verbb\giftvoucher\services\VoucherTypes;

$failures = 0;

function check(string $name, bool $condition): void
{
    global $failures;
    $failures += $condition ? 0 : 1;
    fwrite(STDOUT, $name . ': ' . ($condition ? 'PASS' : 'FAIL') . "\n");
}

$voucherTypes = GiftVoucher::$plugin->getVoucherTypes();
$projectConfig = $app->getProjectConfig();
$suffix = bin2hex(random_bytes(4));

// This script never runs the request that saves project config. The transaction rolls back everything else.
$projectConfig->writeYamlAutomatically = false;
$transaction = $app->getDb()->beginTransaction();

try {
    // Applies a voucher type's config, and returns the error's message if there was one.
    $apply = static function(string $uid, array $config) use ($projectConfig): ?string {
        try {
            $projectConfig->set(VoucherTypes::CONFIG_VOUCHERTYPES_KEY . '.' . $uid, $config);
        } catch (Throwable $e) {
            fwrite(STDOUT, "  {$e->getMessage()}\n");

            return $e->getMessage();
        }

        return null;
    };
    $row = static fn(string $uid): ?array => (new Query())->select(['id', 'name'])->from('{{%giftvoucher_vouchertypes}}')->where(['uid' => $uid])->one() ?: null;
    $siteIds = static fn(int $id): array => array_map('intval', (new Query())->select(['siteId'])->from('{{%giftvoucher_vouchertypes_sites}}')->where(['voucherTypeId' => $id])->orderBy(['siteId' => SORT_ASC])->column());
    $allSiteIds = $app->getSites()->getAllSiteIds();
    sort($allSiteIds);
    $newType = static function(string $handle) use ($allSiteIds, $voucherTypes): VoucherType {
        $type = new VoucherType(['name' => $handle, 'handle' => $handle]);
        $type->setSiteSettings(array_combine($allSiteIds, array_map(static fn(int $id): VoucherTypeSite => new VoucherTypeSite(['siteId' => $id, 'hasUrls' => true, 'uriFormat' => $handle . '/{slug}', 'template' => 'voucher']), $allSiteIds)));

        if (!$voucherTypes->saveVoucherType($type)) {
            throw new RuntimeException(json_encode($type->getErrors()));
        }

        return $type;
    };

    $type = $newType('gvNoSites' . $suffix);
    $other = $newType('gvOther' . $suffix);
    $path = VoucherTypes::CONFIG_VOUCHERTYPES_KEY . '.' . $type->uid;
    $config = $projectConfig->get($path);

    if ($siteIds($type->id) !== $allSiteIds) {
        throw new RuntimeException('The voucher type should start on every site.');
    }

    // Project config drops empty lists, so a type whose sites are all gone has no site settings at all.
    $noSites = array_diff_key($config, ['siteSettings' => true]);
    check('A type’s last site can be taken away', $apply($type->uid, ['name' => 'Renamed'] + $noSites) === null);
    check('The type is on no sites', $siteIds($type->id) === []);
    check('The rest of its settings are applied', ($row($type->uid)['name'] ?? null) === 'Renamed');
    check('Another type keeps its sites', $siteIds($other->id) === $allSiteIds);

    check('The site can be added back', $apply($type->uid, $config) === null && $siteIds($type->id) === $allSiteIds);

    $uid = StringHelper::UUID();
    check('A new type with no sites can be added', $apply($uid, ['name' => 'New', 'handle' => 'gvNewNoSites' . $suffix, 'voucherFieldLayouts' => []] + $noSites) === null);
    $new = $row($uid);
    check('It’s saved with no sites', $new !== null && $siteIds((int)$new['id']) === []);
} finally {
    $transaction->rollBack();
}

check('Nothing is left behind', !(new Query())->from('{{%giftvoucher_vouchertypes}}')->where(['like', 'handle', $suffix])->exists());

exit($failures ? 1 : 0);
