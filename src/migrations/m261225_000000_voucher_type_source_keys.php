<?php
namespace verbb\giftvoucher\migrations;

use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\fields\Codes;
use verbb\giftvoucher\fields\Vouchers;

use Craft;
use craft\db\Migration;
use craft\db\Query;
use craft\services\ProjectConfig;

/**
 * Voucher type sources used to be keyed by the voucher type's ID, which differs between environments. They're now keyed
 * by UID, so update the keys saved for customised sources and in Gift Vouchers and Gift Voucher Codes field settings.
 */
class m261225_000000_voucher_type_source_keys extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        $projectConfig = Craft::$app->getProjectConfig();

        // Don't make the same config changes twice. The IDs also belong to the environment that saved them, so another
        // environment has to take the updated keys from the project config files and not work them out from its own IDs.
        $schemaVersion = (string)$projectConfig->get('plugins.gift-voucher.schemaVersion', true);

        if ($projectConfig->readOnly || version_compare($schemaVersion, '3.1.2', '>=')) {
            return true;
        }

        $uids = (new Query())
            ->select(['id', 'uid'])
            ->from('{{%giftvoucher_vouchertypes}}')
            ->pairs($this->db);

        foreach ([Voucher::class, Code::class] as $elementType) {
            $path = ProjectConfig::PATH_ELEMENT_SOURCES . '.' . $elementType;
            $sources = $projectConfig->get($path);

            if (!is_array($sources)) {
                continue;
            }

            $newSources = $sources;

            foreach ($newSources as $i => $source) {
                if (isset($source['key'])) {
                    $newSources[$i]['key'] = $this->_updateKey($source['key'], $uids);
                }
            }

            if ($newSources !== $sources) {
                $projectConfig->set($path, $newSources, 'Update voucher type source keys');
            }
        }

        foreach ($projectConfig->get(ProjectConfig::PATH_FIELDS) ?? [] as $fieldUid => $field) {
            if (!in_array($field['type'] ?? null, [Vouchers::class, Codes::class], true)) {
                continue;
            }

            $sources = $field['settings']['sources'] ?? null;

            if (!is_array($sources)) {
                continue;
            }

            $newSources = array_map(fn(mixed $key): mixed => $this->_updateKey($key, $uids), $sources);

            if ($newSources !== $sources) {
                $projectConfig->set(ProjectConfig::PATH_FIELDS . '.' . $fieldUid . '.settings.sources', $newSources, 'Update voucher type source keys');
            }
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261225_000000_voucher_type_source_keys cannot be reverted.\n";

        return false;
    }


    // Private Methods
    // =========================================================================

    private function _updateKey(mixed $key, array $uids): mixed
    {
        // Leave the key of a deleted voucher type as it is, since Craft already ignores it.
        if (is_string($key) && preg_match('/^voucherType:(\d+)$/', $key, $match) && isset($uids[$match[1]])) {
            return 'voucherType:' . $uids[$match[1]];
        }

        return $key;
    }
}
