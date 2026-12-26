<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// Checks that a custom amount voucher is refused when its price is $0, and only then.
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
use craft\commerce\events\LineItemEvent;
use craft\commerce\events\OrderLineItemsRefreshEvent;
use craft\commerce\records\Transaction as TransactionRecord;
use craft\commerce\services\LineItems;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\Voucher;
use yii\base\Event;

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
$message = Craft::t('gift-voucher', 'Enter a voucher amount of more than 0.');

$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $newVoucher = static function(bool $customAmount, float $price) use ($commerce, $elements, $store, $voucherTypeId): Voucher {
        $voucher = new Voucher();
        $voucher->typeId = $voucherTypeId;
        $voucher->title = 'Zero amount fixture';
        $voucher->sku = 'ZERO-AMOUNT-' . bin2hex(random_bytes(6));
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

    // A cart holding the voucher, before it's validated, as Commerce has it when a customer adds the voucher.
    $newCart = static function(Voucher $voucher, array $options) use ($commerce, $elements, $store): Order {
        $cart = new Order([
            'number' => bin2hex(random_bytes(16)),
            'storeId' => $store->id,
            'email' => 'zero-amount@example.test',
            'suppressEmails' => true,
        ]);

        if (!$elements->saveElement($cart, false)) {
            throw new RuntimeException(json_encode($cart->getErrors()));
        }

        $cart->addLineItem($commerce->getLineItems()->create($cart, ['purchasableId' => $voucher->id, 'options' => $options]));

        return $cart;
    };

    // The same cart after it's saved without validation, as a cart from before an update would be.
    $storedCart = static function(Voucher $voucher, array $options) use ($elements, $newCart): Order {
        $cart = $newCart($voucher, $options);

        if (!$elements->saveElement($cart, false)) {
            throw new RuntimeException(json_encode($cart->getErrors()));
        }

        return Order::find()->id($cart->id)->one();
    };

    $isRefused = static fn(Order $cart): bool => !$cart->validate() && $cart->getErrors() === ['lineItems.0.options' => [$message]];
    $isSavedAt = static fn(Order $cart, float $price): bool => $elements->saveElement($cart) && Order::find()->id($cart->id)->one()->getLineItems()[0]->getPrice() === $price;

    $custom = $newVoucher(true, 0);

    foreach (['A missing amount' => [], 'Another option without an amount' => ['to' => 'Sam'], 'A blank amount' => ['amount' => ''], 'An amount of spaces' => ['amount' => '  '], 'A zero amount' => ['amount' => '0'], 'A zero amount with decimals' => ['amount' => '0.00'], 'A negative amount' => ['amount' => '-5'], 'An amount that rounds to 0' => ['amount' => '0.001']] as $name => $options) {
        check("{$name} is refused", $isRefused($newCart($custom, $options)));
    }

    $cart = $newCart($custom, ['amount' => '12,50']);
    check('An amount that isn\'t a number gets one error', !$cart->validate() && count($cart->getErrors()['lineItems.0.options']) === 1 && !$isRefused($cart));
    check('The smallest amount is accepted', $isSavedAt($newCart($custom, ['amount' => '0.01']), 0.01));

    // Vouchers that are worth something without an amount, and vouchers that are meant to be free.
    $priced = $newVoucher(true, 10);
    check('A voucher with its own price is accepted without an amount', $isSavedAt($newCart($priced, []), 10.0));

    // The documented cart form posts every option back, including a blank amount.
    $cart = $storedCart($priced, ['amount' => '', 'to' => 'Sam']);
    $cart->getLineItems()[0]->setOptions(['amount' => '', 'to' => 'Alex']);
    check('A voucher with its own price accepts a blank amount posted back', $isSavedAt($cart, 10.0));
    check('A free voucher without a custom amount is accepted', $isSavedAt($newCart($newVoucher(false, 0), []), 0.0));

    // Commerce checks the cart before it updates prices, so the line item still has the last saved price at that point.
    foreach (['a blank amount' => ['amount' => ''], 'a zero amount' => ['amount' => '0'], 'no amount' => []] as $name => $options) {
        $cart = $storedCart($custom, ['amount' => '12.50']);
        $cart->getLineItems()[0]->setOptions($options);
        check("Changing 12.50 to {$name} is refused", $cart->getLineItems()[0]->getPrice() === 12.5 && $isRefused($cart));
    }

    $cart = $storedCart($custom, ['amount' => '12.50']);
    $cart->getLineItems()[0]->qty = 3;
    check('The quantity of a 12.50 voucher can be changed', $isSavedAt($cart, 12.5));

    $cart = $storedCart($custom, ['amount' => '12.50']);
    $cart->getLineItems()[0]->setOptions(['amount' => '20']);
    $cart->validate();
    check('Checking a cart doesn\'t update its price', $cart->getLineItems()[0]->getPrice() === 12.5 && !$cart->getNotices());
    check('Saving it does, and tells the customer', $isSavedAt($cart, 20.0) && count($cart->getNotices()) === 1);

    // A cart that already has a $0 voucher.
    $cart = $storedCart($custom, []);
    $cart->getLineItems()[0]->qty = 2;
    check('Changing the quantity of a $0 voucher is refused', $isRefused($cart));

    $cart = Order::find()->id($cart->id)->one();
    $cart->setEmail('zero-amount-2@example.test');
    check('Changing the email address with a $0 voucher is refused', $isRefused($cart));

    // Commerce recalculates a cart before it validates it for a payment.
    $cart = Order::find()->id($cart->id)->one();
    $cart->recalculate();
    check('Paying with a $0 voucher is refused', $isRefused($cart));

    $removed = Order::find()->id($cart->id)->one();
    $removed->removeLineItem($removed->getLineItems()[0]);
    check('Removing the $0 voucher is accepted', $removed->validate());

    $cleared = Order::find()->id($cart->id)->one();
    $cleared->setLineItems([]);
    check('Clearing the cart is accepted', $cleared->validate());

    $corrected = Order::find()->id($cart->id)->one();
    $corrected->getLineItems()[0]->setOptions(['amount' => '12.50']);
    check('Entering an amount for the $0 voucher is accepted', $isSavedAt($corrected, 12.5));

    // Staff can set prices themselves when an order isn't recalculated.
    $manual = $storedCart($custom, []);
    $manual->setRecalculationMode(Order::RECALCULATION_MODE_NONE);
    check('A $0 voucher is refused when the order isn\'t recalculated', $isRefused($manual));
    $manual->getLineItems()[0]->setPrice(20);
    check('A price set by hand is accepted when the order isn\'t recalculated', $isSavedAt($manual, 20.0));

    // Mark it complete without firing completion events, so no codes are generated inside the fixture.
    $completed = $storedCart($custom, []);
    $completed->isCompleted = true;
    $completed->dateOrdered = new DateTime();

    if (!$elements->saveElement($completed, false)) {
        throw new RuntimeException(json_encode($completed->getErrors()));
    }

    check('A completed order with a $0 voucher can still be saved', $isSavedAt(Order::find()->id($completed->id)->one(), 0.0));

    // A site that sets the price when Commerce fills in a line item.
    $setPrice = static fn(LineItemEvent $event) => $event->lineItem->setPrice(20);
    $old = $storedCart($custom, []);
    Event::on(LineItems::class, LineItems::EVENT_POPULATE_LINE_ITEM, $setPrice);
    $cart = $newCart($custom, []);
    check('A price from the site\'s populateLineItem listener is accepted', $isSavedAt($cart, 20.0));
    check('A $0 voucher from before that listener is accepted', $isSavedAt(Order::find()->id($old->id)->one(), 20.0));
    Event::off(LineItems::class, LineItems::EVENT_POPULATE_LINE_ITEM, $setPrice);
    check('Its price is refused again without the listener', $isRefused(Order::find()->id($cart->id)->one()));

    // Commerce takes a sale off the promotional price only, so the code is still worth the voucher's price.
    $setSale = static fn(LineItemEvent $event) => $event->lineItem->setPromotionalPrice(0);
    Event::on(LineItems::class, LineItems::EVENT_POPULATE_LINE_ITEM, $setSale);
    $cart = $newCart($priced, []);
    check('A voucher on sale for $0 is accepted', $isSavedAt($cart, 10.0) && $cart->getLineItems()[0]->getSalePrice() === 0.0);
    Event::off(LineItems::class, LineItems::EVENT_POPULATE_LINE_ITEM, $setSale);

    // A site that sets prices for the whole order. Commerce only does that while it recalculates, so the price isn't known before then.
    foreach ([Order::EVENT_BEFORE_LINE_ITEMS_REFRESHED, Order::EVENT_AFTER_LINE_ITEMS_REFRESHED] as $eventName) {
        $setPrices = static function(OrderLineItemsRefreshEvent $event) use ($eventName): void {
            foreach ($event->lineItems as $lineItem) {
                $eventName === Order::EVENT_BEFORE_LINE_ITEMS_REFRESHED ? $lineItem->setOptions(['amount' => '30']) : $lineItem->setPrice(30);
            }
        };
        Event::on(Order::class, $eventName, $setPrices);
        $cart = $newCart($custom, []);
        check("A price from the site's {$eventName} listener is accepted", $isSavedAt($cart, 30.0));
        $cart = Order::find()->id($cart->id)->one();
        $cart->setEmail('zero-amount-3@example.test');
        check("{$eventName}: that cart can still be updated", $isSavedAt($cart, 30.0));
        $cart = Order::find()->id($cart->id)->one();
        $cart->recalculate();
        check("{$eventName}: that cart can still be paid for", $isSavedAt($cart, 30.0));
        Event::off(Order::class, $eventName, $setPrices);
    }

    check('A $0 voucher is refused again without those listeners', $isRefused($newCart($custom, [])));

    // Commerce can take a payment and then fail to complete the order, which staff then complete themselves.
    foreach ([TransactionRecord::TYPE_PURCHASE, TransactionRecord::TYPE_AUTHORIZE] as $type) {
        $paid = $storedCart($custom, []);
        check("Before a payment ({$type}), a \$0 voucher is refused", $isRefused($paid));

        // Commerce's own service would complete the order
        $payment = $commerce->getTransactions()->createTransaction($paid, null, $type);
        $record = new TransactionRecord();
        $record->setAttributes([
            'orderId' => $paid->id,
            'gatewayId' => $commerce->getGateways()->getAllGateways()->first()->id,
            'hash' => $payment->hash,
            'type' => $type,
            'status' => TransactionRecord::STATUS_SUCCESS,
            'amount' => 50,
            'paymentAmount' => 50,
            'currency' => $payment->currency,
            'paymentCurrency' => $payment->paymentCurrency,
            'paymentRate' => $payment->paymentRate,
        ], false);
        $record->save(false);

        $paid = Order::find()->id($paid->id)->one();
        check("After it ({$type}), the order can be saved", !$paid->isCompleted && $paid->validate());
    }
} finally {
    $transaction->rollBack();
}
