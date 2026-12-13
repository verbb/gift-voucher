<?php
namespace verbb\giftvoucher\migrations;

use verbb\giftvoucher\elements\Code;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\migrations\BaseContentRefactorMigration;

/**
 * Recovers code custom field values for installs that upgraded to Craft 5 before `m231229_000000_content_refactor`
 * included codes. Their values are still in the old `content` table, which Craft keeps until it's empty.
 */
class m261209_000000_code_content_refactor extends BaseContentRefactorMigration
{
    // Properties
    // =========================================================================

    // Keep the old rows. Fields may have been renamed or removed since the upgrade, in which case a value can't be
    // mapped and the old row is the only copy left. Craft 5 never reads the table, so leaving it is harmless.
    protected bool $preserveOldData = true;


    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        // Nothing to recover once the old content table is gone (fresh installs, or every row already moved).
        if (!$this->db->tableExists('{{%content}}')) {
            return true;
        }

        // Every Craft 4 code had a content row, but there's only something to recover if the Code layout has fields.
        $fieldLayout = Craft::$app->getFields()->getLayoutByType(Code::class);

        if (!$fieldLayout->getCustomFieldElements()) {
            return true;
        }

        // Only recover codes that still have an old content row and have no Craft 5 content on any site, so values
        // saved since the upgrade are never overwritten. Resolve the IDs up front, because `updateElements()` reuses
        // the ID condition after writing the content, which would change the result of a subquery.
        $codeIds = (new Query())
            ->select(['codes.id'])
            ->distinct()
            ->from(['codes' => '{{%giftvoucher_codes}}'])
            ->innerJoin(['c' => '{{%content}}'], '[[c.elementId]] = [[codes.id]]')
            ->where([
                'not exists', (new Query())
                    ->from(['es' => Table::ELEMENTS_SITES])
                    ->where('[[es.elementId]] = [[codes.id]]')
                    ->andWhere(['not', ['es.content' => null]]),
            ])
            ->column($this->db);

        // Each ID becomes a bound parameter in several statements, and PostgreSQL allows at most 65,535 per statement.
        // Batches are safe because the old rows are preserved, so no batch can drop the table before the next one.
        foreach (array_chunk($codeIds, 1000) as $batchIds) {
            $this->updateElements($batchIds, $fieldLayout);
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261209_000000_code_content_refactor cannot be reverted.\n";

        return false;
    }
}
