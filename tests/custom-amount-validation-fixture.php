<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// Checks that a custom voucher amount that isn't a number is refused, instead of selling the voucher for its own price.
// The voucher code field layout must have no required fields, as those stop a line item before its amount is checked.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherTypeId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_TYPE_ID');

if (!$craftPath || !$voucherTypeId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_TYPE_ID for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\Voucher;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }

    echo $name . ": PASS\n";
}

foreach (Craft::$app->getFields()->getLayoutByType(Code::class)->getCustomFieldElements() as $layoutElement) {
    if ($layoutElement->required) {
        throw new RuntimeException('The voucher code field layout must have no required fields.');
    }
}

$commerce = Commerce::getInstance();
$elements = Craft::$app->getElements();
$store = $commerce->getStores()->getPrimaryStore();

$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $newVoucher = static function(bool $customAmount, float $price) use ($commerce, $elements, $store, $voucherTypeId): Voucher {
        $voucher = new Voucher();
        $voucher->typeId = $voucherTypeId;
        $voucher->title = 'Custom amount validation fixture';
        $voucher->sku = 'AMOUNT-VALIDATION-' . bin2hex(random_bytes(6));
        $voucher->price = $price;
        $voucher->customAmount = $customAmount;
        $voucher->promotable = true;
        $voucher->availableForPurchase = true;
        $voucher->taxCategoryId = $commerce->getTaxCategories()->getDefaultTaxCategory()->id;
        $voucher->shippingCategoryId = $commerce->getShippingCategories()->getDefaultShippingCategory($store->id)->id;

        if (!$elements->saveElement($voucher)) {
            throw new RuntimeException(json_encode($voucher->getErrors()));
        }

        return Voucher::find()->id($voucher->id)->status(null)->one();
    };

    // A cart holding the voucher, before it's validated, as Commerce has it when a customer updates their cart.
    $newCart = static function(Voucher $voucher, array $options, int $qty = 1) use ($commerce, $elements, $store): Order {
        $cart = new Order([
            'number' => bin2hex(random_bytes(16)),
            'storeId' => $store->id,
            'email' => 'custom-amount-validation@example.test',
            'suppressEmails' => true,
        ]);

        if (!$elements->saveElement($cart, false)) {
            throw new RuntimeException(json_encode($cart->getErrors()));
        }

        $cart->addLineItem($commerce->getLineItems()->create($cart, ['purchasableId' => $voucher->id, 'options' => $options, 'qty' => $qty]));

        return $cart;
    };

    // The errors on the cart's first line item, without the "lineItems.0." that Commerce puts before each attribute.
    $lineItemErrors = static function(Order $cart): array {
        $cart->validate();
        $errors = [];

        foreach ($cart->getErrors() as $attribute => $messages) {
            if (str_starts_with($attribute, 'lineItems.0.')) {
                $errors[substr($attribute, strlen('lineItems.0.'))] = $messages;
            }
        }

        return $errors;
    };

    $custom = $newVoucher(true, 0);

    foreach (['12.50' => 12.5, '25' => 25.0, ' 50 ' => 50.0] as $amount => $price) {
        $cart = $newCart($custom, ['amount' => (string)$amount]);
        check("“{$amount}” is accepted and charged", $lineItemErrors($cart) === [] && $cart->getLineItems()[0]->getPrice() === $price);
    }

    foreach (['12,50', '1,000', '$50', '50 USD', 'abc'] as $amount) {
        check("“{$amount}” is refused", array_keys($lineItemErrors($newCart($custom, ['amount' => $amount]))) === ['options']);
    }

    check('A list is refused', array_keys($lineItemErrors($newCart($custom, ['amount' => ['50']]))) === ['options']);

    // These keep the voucher's own price. Without one, they're refused, which custom-amount-zero-fixture.php checks.
    $priced = $newVoucher(true, 10);

    foreach (['a missing amount' => [], 'a blank amount' => ['amount' => ''], 'an amount of spaces' => ['amount' => '  '], 'a zero amount' => ['amount' => '0'], 'a negative amount' => ['amount' => '-5']] as $name => $options) {
        $cart = $newCart($priced, $options);
        check("The cart still accepts {$name} for a voucher with its own price", $lineItemErrors($cart) === [] && $cart->getLineItems()[0]->getPrice() === 10.0);
    }

    check('A custom amount voucher with its own price refuses “12,50” too', array_keys($lineItemErrors($newCart($priced, ['amount' => '12,50']))) === ['options']);

    $fixed = $newVoucher(false, 10);
    $cart = $newCart($fixed, ['amount' => '12,50']);
    check('A fixed-price voucher still ignores a posted amount', $lineItemErrors($cart) === [] && $cart->getLineItems()[0]->getPrice() === 10.0);

    // Commerce's own rules must still run for a voucher.
    $rules = $custom->getLineItemRules($newCart($custom, [])->getLineItems()[0]);
    $attributes = array_merge(...array_map(static fn(array $rule): array => (array)$rule[0], $rules));
    check('Commerce\'s availability and quantity rules are kept', in_array('purchasableId', $attributes, true) && in_array('qty', $attributes, true));

    // A cart saved with a bad amount before the update.
    $cart = $newCart($custom, ['amount' => '12,50']);

    if (!$elements->saveElement($cart, false)) {
        throw new RuntimeException(json_encode($cart->getErrors()));
    }

    $stored = Order::find()->id($cart->id)->one();
    check('A stored cart with a bad amount can\'t be saved with validation, which stops payment', !$elements->saveElement($stored) && $stored->hasErrors('lineItems.0.options'));

    $stored = Order::find()->id($cart->id)->one();
    $lineItem = $stored->getLineItems()[0];
    $lineItem->setOptions(['amount' => '12.50']);
    $stored->addLineItem($lineItem);
    check('Correcting the amount fixes that cart', $lineItemErrors($stored) === []);

    $stored = Order::find()->id($cart->id)->one();
    $stored->removeLineItem($stored->getLineItems()[0]);
    check('Removing the voucher fixes that cart', $lineItemErrors($stored) === [] && !$stored->hasErrors('lineItems'));

    // Two bad amounts from before the update. Commerce validates every line, so fixing only one of them isn't enough.
    $twoBadAmounts = $newCart($custom, ['amount' => '12,50']);
    $twoBadAmounts->addLineItem($commerce->getLineItems()->create($twoBadAmounts, ['purchasableId' => $custom->id, 'options' => ['amount' => '$50']]));

    if (!$elements->saveElement($twoBadAmounts, false)) {
        throw new RuntimeException(json_encode($twoBadAmounts->getErrors()));
    }

    $getTwoBadAmounts = static fn(): Order => Order::find()->id($twoBadAmounts->id)->one();
    check('The cart is stored with two bad amounts', count($getTwoBadAmounts()->getLineItems()) === 2);

    $stored = $getTwoBadAmounts();
    $stored->removeLineItem($stored->getLineItems()[0]);
    check('Removing one of two bad amounts is refused', !$elements->saveElement($stored) && $stored->hasErrors('lineItems.0.options'));
    check('The refused cart still has both', count($getTwoBadAmounts()->getLineItems()) === 2);

    $stored = $getTwoBadAmounts();

    foreach ($stored->getLineItems() as $lineItem) {
        $stored->removeLineItem($lineItem);
    }

    check('Removing both bad amounts together is accepted', $stored->getLineItems() === [] && $stored->validate());

    // What Commerce does for `clearLineItems`.
    $stored = $getTwoBadAmounts();
    $stored->setLineItems([]);
    check('Clearing the cart is accepted', $stored->validate() && $elements->saveElement($stored));
    check('The cleared cart is empty', $getTwoBadAmounts()->getLineItems() === []);

    // Mark it complete without firing completion events, so no codes are generated inside the fixture.
    $completed = Order::find()->id($cart->id)->one();
    $completed->isCompleted = true;
    $completed->dateOrdered = new DateTime();

    if (!$elements->saveElement($completed, false)) {
        throw new RuntimeException(json_encode($completed->getErrors()));
    }

    $completed = Order::find()->id($cart->id)->one();
    check('A completed order with a bad amount can still be saved', $lineItemErrors($completed) === [] && $elements->saveElement($completed));
} finally {
    $transaction->rollBack();
}
