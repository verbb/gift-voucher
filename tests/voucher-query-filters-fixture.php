<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. It creates four vouchers of the
// test voucher's type inside a transaction and rolls everything back.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');

if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use verbb\giftvoucher\elements\Voucher;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }

    echo $name . ": PASS\n";
}

$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $source = Voucher::find()->id($voucherId)->status(null)->one();
    check('The test voucher exists', $source !== null);

    $ids = [];
    $suffix = strtoupper(bin2hex(random_bytes(4)));

    foreach ([
        'standard' => [],
        'notForSale' => ['availableForPurchase' => false],
        'notPromotable' => ['promotable' => false],
        'free' => ['price' => 0],
    ] as $name => $config) {
        $voucher = new Voucher($config + [
            'typeId' => $source->typeId,
            'siteId' => $source->siteId,
            'title' => 'Query filter ' . $name,
            'sku' => 'QUERY-FILTER-' . $suffix . '-' . $name,
            'price' => 25,
            'promotable' => true,
            'availableForPurchase' => true,
            'taxCategoryId' => $source->taxCategoryId,
            'shippingCategoryId' => $source->shippingCategoryId,
        ]);

        if (!Craft::$app->getElements()->saveElement($voucher)) {
            throw new RuntimeException(json_encode($voucher->getErrors()));
        }

        $ids[$name] = $voucher->id;
    }

    $all = array_keys($ids);
    $query = static fn() => Voucher::find()->id(array_values($ids))->siteId($source->siteId)->status(null);
    // The names of the vouchers a query returns, in the order they were created
    $names = static fn($query): array => array_keys(array_intersect($ids, $query->ids()));

    // [param, value, vouchers returned]
    $filters = [
        ['promotable', true, ['standard', 'notForSale', 'free']],
        ['promotable', false, ['notPromotable']],
        ['promotable', '1', ['standard', 'notForSale', 'free']],
        ['promotable', '0', ['notPromotable']],
        ['promotable', '', $all],
        ['promotable', null, $all],
        ['availableForPurchase', true, ['standard', 'notPromotable', 'free']],
        ['availableForPurchase', false, ['notForSale']],
        ['availableForPurchase', '1', ['standard', 'notPromotable', 'free']],
        ['availableForPurchase', '0', ['notForSale']],
        ['availableForPurchase', '', $all],
        ['availableForPurchase', null, $all],
        ['price', 0, ['free']],
        ['price', 0.0, ['free']],
        ['price', '0', ['free']],
        ['price', 25, ['standard', 'notForSale', 'notPromotable']],
        ['price', 99, []],
        ['price', '< 1', ['free']],
        ['price', '', $all],
        ['price', [], $all],
        ['price', null, $all],
    ];

    foreach ($filters as [$param, $value, $expected]) {
        $label = $param . ' ' . json_encode($value);
        check("{$label} as a method", $names($query()->$param($value)) === $expected);
        check("{$label} as criteria, as in Twig", $names(Craft::configure($query(), [$param => $value])) === $expected);
    }

    foreach (['promotable', 'availableForPurchase'] as $param) {
        check("{$param} without a value means true", $names($query()->$param()) === $names($query()->$param(true)));
        check("An empty list for {$param} isn't a filter", $names(Craft::configure($query(), [$param => []])) === $all);

        // Criteria can be text, such as a value from a link. The methods take a boolean.
        foreach (['true' => true, 'false' => false, 'not 1' => false, 'not 0' => true] as $value => $same) {
            check("{$param} \"{$value}\" as criteria", $names(Craft::configure($query(), [$param => $value])) === $names($query()->$param($same)));
        }

        check("{$param} can be cleared", $names($query()->$param(false)->$param(null)) === $all);
    }

    check('The filters work together', $names($query()->promotable()->availableForPurchase()->price(0)) === ['free']);
} finally {
    $transaction->rollBack();
}
