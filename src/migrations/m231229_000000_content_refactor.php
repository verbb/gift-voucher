<?php
namespace verbb\giftvoucher\migrations;

use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\models\VoucherType;

use Craft;
use craft\db\Query;
use craft\migrations\BaseContentRefactorMigration;

class m231229_000000_content_refactor extends BaseContentRefactorMigration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        // Query the table directly, because the voucher types service selects columns that later migrations add.
        $voucherTypes = (new Query())
            ->select(['id', 'fieldLayoutId'])
            ->from('{{%giftvoucher_vouchertypes}}')
            ->all();

        foreach ($voucherTypes as $voucherType) {
            $type = new VoucherType($voucherType);

            $this->updateElements(
                (new Query())->from('{{%giftvoucher_vouchers}}')->where(['typeId' => $type->id]),
                $type->getFieldLayout(),
            );
        }

        // Codes have their own content (the Code field layout), which needs moving as well.
        $this->updateElements(
            (new Query())->from('{{%giftvoucher_codes}}'),
            Craft::$app->getFields()->getLayoutByType(Code::class),
        );

        return true;
    }

    public function safeDown(): bool
    {
        echo "m231229_000000_content_refactor cannot be reverted.\n";

        return false;
    }
}
