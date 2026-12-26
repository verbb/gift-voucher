<?php
namespace verbb\giftvoucher\migrations;

use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\Voucher;

use Craft;
use craft\db\Migration;
use craft\db\Table;
use craft\helpers\Db;
use craft\records\FieldLayout;

class Install extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        $this->createTables();
        $this->createIndexes();
        $this->addForeignKeys();

        // Don't make the same config changes twice
        $installed = (Craft::$app->getProjectConfig()->get('plugins.gift-voucher', true) !== null);
        $configExists = (Craft::$app->getProjectConfig()->get('giftVoucher', true) !== null);

        if (!$installed && !$configExists) {
            $this->insert(FieldLayout::tableName(), ['type' => Code::class]);
        }

        return true;
    }

    public function safeDown(): bool
    {
        // Do this first. Dropping a table commits the transaction on MySQL, so a failed delete couldn't be rolled back after it.
        $this->deleteElements();
        $this->dropProjectConfig();
        $this->dropForeignKeys();
        $this->dropTables();

        return true;
    }

    public function createTables(): void
    {
        $this->archiveTableIfExists('{{%giftvoucher_codes}}');
        $this->createTable('{{%giftvoucher_codes}}', [
            'id' => $this->primaryKey(),
            'voucherId' => $this->integer(),
            'orderId' => $this->integer(),
            'lineItemId' => $this->integer(),
            'codeKey' => $this->string()->notNull(),
            'originalAmount' => $this->decimal(12, 2)->notNull(),
            'currentAmount' => $this->decimal(12, 2)->notNull(),
            'expiryDate' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->archiveTableIfExists('{{%giftvoucher_redemptions}}');
        $this->createTable('{{%giftvoucher_redemptions}}', [
            'id' => $this->primaryKey(),
            'reservationId' => $this->integer(),
            'codeId' => $this->integer(),
            'orderId' => $this->integer(),
            'amount' => $this->decimal(12, 2)->notNull(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->archiveTableIfExists('{{%giftvoucher_reservations}}');
        $this->createTable('{{%giftvoucher_reservations}}', [
            'id' => $this->primaryKey(),
            'codeId' => $this->integer()->notNull(),
            'orderId' => $this->integer(),
            'orderNumber' => $this->string()->notNull(),
            'amount' => $this->decimal(12, 2)->notNull(),
            'status' => $this->string()->notNull(),
            'transactionHash' => $this->string(),
            'message' => $this->text(),
            'dateResolved' => $this->dateTime(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->archiveTableIfExists('{{%giftvoucher_vouchers}}');
        $this->createTable('{{%giftvoucher_vouchers}}', [
            'id' => $this->primaryKey(),
            'typeId' => $this->integer(),
            'taxCategoryId' => $this->integer()->notNull(),
            'shippingCategoryId' => $this->integer()->notNull(),
            'postDate' => $this->dateTime(),
            'expiryDate' => $this->dateTime(),
            'promotable' => $this->boolean(),
            'availableForPurchase' => $this->boolean(),
            'sku' => $this->string()->notNull(),
            'price' => $this->decimal(12, 2)->notNull(),
            'customAmount' => $this->boolean(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->archiveTableIfExists('{{%giftvoucher_vouchertypes}}');
        $this->createTable('{{%giftvoucher_vouchertypes}}', [
            'id' => $this->primaryKey(),
            'fieldLayoutId' => $this->integer(),
            'name' => $this->string()->notNull(),
            'handle' => $this->string()->notNull(),
            'skuFormat' => $this->string(),
            'descriptionFormat' => $this->string(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->archiveTableIfExists('{{%giftvoucher_vouchertypes_sites}}');
        $this->createTable('{{%giftvoucher_vouchertypes_sites}}', [
            'id' => $this->primaryKey(),
            'voucherTypeId' => $this->integer()->notNull(),
            'siteId' => $this->integer()->notNull(),
            'uriFormat' => $this->text(),
            'template' => $this->string(500),
            'hasUrls' => $this->boolean(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
    }

    public function createIndexes(): void
    {
        $this->createIndex(null, '{{%giftvoucher_codes}}', 'codeKey', true);
        $this->createIndex(null, '{{%giftvoucher_codes}}', 'voucherId', false);
        $this->createIndex(null, '{{%giftvoucher_codes}}', 'orderId', false);
        $this->createIndex(null, '{{%giftvoucher_codes}}', 'lineItemId', false);

        $this->createIndex(null, '{{%giftvoucher_redemptions}}', 'codeId', false);
        $this->createIndex(null, '{{%giftvoucher_redemptions}}', 'orderId', false);
        $this->createIndex(null, '{{%giftvoucher_redemptions}}', 'reservationId', true);

        $this->createIndex(null, '{{%giftvoucher_reservations}}', ['codeId', 'orderNumber'], true);
        $this->createIndex(null, '{{%giftvoucher_reservations}}', 'orderId', false);
        $this->createIndex(null, '{{%giftvoucher_reservations}}', 'status', false);

        $this->createIndex(null, '{{%giftvoucher_vouchers}}', 'sku', false);
        $this->createIndex(null, '{{%giftvoucher_vouchers}}', 'typeId', false);
        $this->createIndex(null, '{{%giftvoucher_vouchers}}', 'taxCategoryId', false);
        $this->createIndex(null, '{{%giftvoucher_vouchers}}', 'shippingCategoryId', false);

        $this->createIndex(null, '{{%giftvoucher_vouchertypes}}', 'handle', true);
        $this->createIndex(null, '{{%giftvoucher_vouchertypes}}', 'fieldLayoutId', false);

        $this->createIndex(null, '{{%giftvoucher_vouchertypes_sites}}', ['voucherTypeId', 'siteId'], true);
        $this->createIndex(null, '{{%giftvoucher_vouchertypes_sites}}', 'siteId', false);
    }

    public function addForeignKeys(): void
    {
        $this->addForeignKey(null, '{{%giftvoucher_codes}}', 'id', '{{%elements}}', ['id'], 'CASCADE');
        $this->addForeignKey(null, '{{%giftvoucher_codes}}', 'lineItemId', '{{%commerce_lineitems}}', ['id'], 'SET NULL');
        $this->addForeignKey(null, '{{%giftvoucher_codes}}', 'orderId', '{{%commerce_orders}}', ['id'], 'SET NULL');
        $this->addForeignKey(null, '{{%giftvoucher_codes}}', 'voucherId', '{{%giftvoucher_vouchers}}', ['id'], 'SET NULL');

        $this->addForeignKey(null, '{{%giftvoucher_redemptions}}', 'codeId', '{{%giftvoucher_codes}}', ['id'], 'SET NULL');
        $this->addForeignKey(null, '{{%giftvoucher_redemptions}}', 'orderId', '{{%commerce_orders}}', ['id'], 'SET NULL');
        $this->addForeignKey(null, '{{%giftvoucher_redemptions}}', 'reservationId', '{{%giftvoucher_reservations}}', ['id'], 'SET NULL');

        $this->addForeignKey(null, '{{%giftvoucher_reservations}}', 'codeId', '{{%giftvoucher_codes}}', ['id'], 'CASCADE');
        $this->addForeignKey(null, '{{%giftvoucher_reservations}}', 'orderId', '{{%commerce_orders}}', ['id'], 'SET NULL');

        $this->addForeignKey(null, '{{%giftvoucher_vouchers}}', ['id'], '{{%elements}}', ['id'], 'CASCADE');
        $this->addForeignKey(null, '{{%giftvoucher_vouchers}}', ['shippingCategoryId'], '{{%commerce_shippingcategories}}', ['id']);
        $this->addForeignKey(null, '{{%giftvoucher_vouchers}}', ['taxCategoryId'], '{{%commerce_taxcategories}}', ['id']);
        $this->addForeignKey(null, '{{%giftvoucher_vouchers}}', ['typeId'], '{{%giftvoucher_vouchertypes}}', ['id'], 'CASCADE');

        $this->addForeignKey(null, '{{%giftvoucher_vouchertypes}}', ['fieldLayoutId'], '{{%fieldlayouts}}', ['id'], 'SET NULL');

        $this->addForeignKey(null, '{{%giftvoucher_vouchertypes_sites}}', ['siteId'], '{{%sites}}', ['id'], 'CASCADE', 'CASCADE');
        $this->addForeignKey(null, '{{%giftvoucher_vouchertypes_sites}}', ['voucherTypeId'], '{{%giftvoucher_vouchertypes}}', ['id'], 'CASCADE');
    }

    public function deleteElements(): void
    {
        // Includes trashed elements. Commerce's purchasable rows go with them, while line items on orders keep their details and only lose the link.
        $this->delete(Table::ELEMENTS, ['type' => Code::class]);
        $this->delete(Table::ELEMENTS, ['type' => Voucher::class]);
    }

    public function dropTables(): void
    {
        $this->dropTableIfExists('{{%giftvoucher_codes}}');
        $this->dropTableIfExists('{{%giftvoucher_redemptions}}');
        $this->dropTableIfExists('{{%giftvoucher_reservations}}');
        $this->dropTableIfExists('{{%giftvoucher_vouchers}}');
        $this->dropTableIfExists('{{%giftvoucher_vouchertypes}}');
        $this->dropTableIfExists('{{%giftvoucher_vouchertypes_sites}}');
    }

    public function dropForeignKeys(): void
    {
        if ($this->db->tableExists('{{%giftvoucher_codes}}')) {
            $this->dropForeignKeyIfExists('{{%giftvoucher_codes}}', 'id');
            $this->dropForeignKeyIfExists('{{%giftvoucher_codes}}', 'lineItemId');
            $this->dropForeignKeyIfExists('{{%giftvoucher_codes}}', 'orderId');
            $this->dropForeignKeyIfExists('{{%giftvoucher_codes}}', 'voucherId');
        }

        if ($this->db->tableExists('{{%giftvoucher_redemptions}}')) {
            $this->dropForeignKeyIfExists('{{%giftvoucher_redemptions}}', 'codeId');
            $this->dropForeignKeyIfExists('{{%giftvoucher_redemptions}}', 'orderId');
            $this->dropForeignKeyIfExists('{{%giftvoucher_redemptions}}', 'reservationId');
        }

        if ($this->db->tableExists('{{%giftvoucher_reservations}}')) {
            $this->dropForeignKeyIfExists('{{%giftvoucher_reservations}}', 'codeId');
            $this->dropForeignKeyIfExists('{{%giftvoucher_reservations}}', 'orderId');
        }

        if ($this->db->tableExists('{{%giftvoucher_vouchers}}')) {
            $this->dropForeignKeyIfExists('{{%giftvoucher_vouchers}}', 'id');
            $this->dropForeignKeyIfExists('{{%giftvoucher_vouchers}}', 'shippingCategoryId');
            $this->dropForeignKeyIfExists('{{%giftvoucher_vouchers}}', 'taxCategoryId');
            $this->dropForeignKeyIfExists('{{%giftvoucher_vouchers}}', 'typeId');
        }

        if ($this->db->tableExists('{{%giftvoucher_vouchertypes}}')) {
            $this->dropForeignKeyIfExists('{{%giftvoucher_vouchertypes}}', 'fieldLayoutId');
        }

        if ($this->db->tableExists('{{%giftvoucher_vouchertypes_sites}}')) {
            $this->dropForeignKeyIfExists('{{%giftvoucher_vouchertypes_sites}}', 'siteId');
            $this->dropForeignKeyIfExists('{{%giftvoucher_vouchertypes_sites}}', 'voucherTypeId');
        }
    }

    public function dropProjectConfig(): void
    {
        Craft::$app->getProjectConfig()->remove('giftVoucher');
    }
}
