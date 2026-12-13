<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// Checks that a customer who enters a custom voucher amount pays that amount while a Commerce sale covers the voucher.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherTypeId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_TYPE_ID');

if (!$craftPath || !$voucherTypeId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_TYPE_ID for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\commerce\models\LineItem;
use craft\commerce\models\Sale;
use verbb\giftvoucher\elements\Voucher;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }

    echo $name . ": PASS\n";
}

$commerce = Commerce::getInstance();
$store = $commerce->getStores()->getPrimaryStore();

if ($commerce->getSales()->getAllSales()) {
    throw new RuntimeException('The development site must have no sales of its own, as they would add to this one.');
}

$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $newVoucher = static function(bool $customAmount) use ($commerce, $store, $voucherTypeId): Voucher {
        $voucher = new Voucher();
        $voucher->typeId = $voucherTypeId;
        $voucher->title = 'Custom amount fixture';
        $voucher->sku = 'CUSTOM-AMOUNT-' . bin2hex(random_bytes(6));
        $voucher->price = 10;
        $voucher->customAmount = $customAmount;
        $voucher->promotable = true;
        $voucher->taxCategoryId = $commerce->getTaxCategories()->getDefaultTaxCategory()->id;
        $voucher->shippingCategoryId = $commerce->getShippingCategories()->getDefaultShippingCategory($store->id)->id;

        if (!Craft::$app->getElements()->saveElement($voucher)) {
            throw new RuntimeException(json_encode($voucher->getErrors()));
        }

        return Voucher::find()->id($voucher->id)->status(null)->one();
    };
    $lineItem = static fn(Voucher $voucher, array $options = []): LineItem => $commerce->getLineItems()->create(new Order(['storeId' => $store->id, 'number' => bin2hex(random_bytes(16))]), ['purchasableId' => $voucher->id, 'options' => $options]);

    $sale = new Sale();
    $sale->name = 'Custom amount fixture';
    $sale->enabled = true;
    $sale->apply = 'byPercent';
    $sale->applyAmount = -0.25;
    $sale->allGroups = $sale->allPurchasables = $sale->allCategories = true;
    $sale->categoryRelationshipType = 'element';

    if (!$commerce->getSales()->saveSale($sale)) {
        throw new RuntimeException(json_encode($sale->getErrors()));
    }

    $custom = $newVoucher(true);
    $item = $lineItem($custom, ['amount' => '100']);
    check('A custom amount is charged in full', $item->getPrice() === 100.0 && $item->getSalePrice() === 100.0);
    check('A custom voucher without an amount keeps the sale price', $lineItem($custom)->getSalePrice() === 7.5);

    $fixed = $newVoucher(false);
    check('A fixed-price voucher keeps the sale price', $lineItem($fixed)->getSalePrice() === 7.5 && $lineItem($fixed)->getPrice() === 10.0);
    check('A fixed-price voucher ignores a posted amount', $lineItem($fixed, ['amount' => '100'])->getSalePrice() === 7.5);
} finally {
    $transaction->rollBack();
}
