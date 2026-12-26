<?php
namespace verbb\giftvoucher\adjusters;

use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\events\VoucherAdjustmentsEvent;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;

use craft\commerce\Plugin as Commerce;
use craft\commerce\adjusters\Discount as DiscountAdjuster;
use craft\commerce\base\AdjusterInterface;
use craft\commerce\db\Table;
use craft\commerce\elements\Order;
use craft\commerce\helpers\Currency;
use craft\commerce\models\Discount;
use craft\commerce\models\OrderAdjustment;
use craft\commerce\models\Store;
use craft\commerce\records\TaxRate;

use DateTime;

class GiftVoucherAdjuster extends Component implements AdjusterInterface
{
    // Static Methods
    // =========================================================================

    /**
     * The least an order can cost, however much its vouchers cover. With the Shipping strategy for the minimum total
     * price, Commerce always charges at least the shipping cost, so any more from a voucher would be lost.
     */
    public static function getMinimumTotal(Order $order): float
    {
        if ($order->getStore()->getMinimumTotalPriceStrategy() !== Store::MINIMUM_TOTAL_PRICE_STRATEGY_SHIPPING) {
            return 0;
        }

        // Commerce 5.1 doesn't round the shipping it adds up, and `Currency::round()` throws on the tiny amounts that can
        // leave.
        $decimals = Commerce::getInstance()->getCurrencies()->getSubunitFor($order->currency);

        return max(round($order->getTotalShippingCost(), $decimals), 0);
    }


    // Constants
    // =========================================================================

    public const ADJUSTMENT_TYPE = 'voucher';
    public const EVENT_AFTER_VOUCHER_ADJUSTMENTS_CREATED = 'afterVoucherAdjustmentsCreated';


    // Properties
    // =========================================================================

    private ?float $_orderTotal = null;


    // Public Methods
    // =========================================================================

    public function adjust(Order $order): array
    {
        $adjustments = [];

        $settings = GiftVoucher::$plugin->getSettings();

        // Vouchers can't cover more than the amount they can take off the price
        $this->_orderTotal = Currency::round($order->getTotal() - self::getMinimumTotal($order), $order->currency);

        if (!$settings->includeShipping) {
            $this->_orderTotal = min($this->_orderTotal, $this->_getItemTotalWithoutShipping($order));
        }

        $this->_orderTotal = $this->_removeRemainder(max($this->_orderTotal, 0), $order);

        // Code storage controls the cart UI; durable reservations protect the value once payment starts.
        $giftVoucherCodes = GiftVoucher::$plugin->getCodeStorage()->getCodeKeys($order);

        // Rebuild a completed order's vouchers from the value it holds or has already redeemed. Otherwise recalculating
        // it in the control panel drops value the codes have already given up. Code storage is usually empty by now, but
        // can still have the codes when a webhook completed the order, and they'd be checked against balances already
        // spent. An order that's still completing may not hold anything yet, so it keeps using its stored codes.
        if ($order->isCompleted && (!$giftVoucherCodes || $this->_isSavedAsCompleted($order))) {
            return $this->_getCompletedOrderAdjustments($order);
        }

        if (!$giftVoucherCodes || count($giftVoucherCodes) == 0) {
            return [];
        }

        foreach ($giftVoucherCodes as $giftVoucherCode) {
            $voucherCode = Code::find()->where(['=', 'codeKey', $giftVoucherCode])->one();

            if ($voucherCode) {
                $adjustment = $this->_getAdjustment($order, $voucherCode);

                if ($adjustment) {
                    $adjustments[] = $adjustment;
                }
            }
        }

        // Check to see if the order's coupon belongs to a discount that should stop processing. Look up only the
        // order's own coupon, as loading every coupon of every discount gets slow with thousands of generated codes.
        if ($settings->stopProcessing && $order->couponCode) {
            // Commerce matches coupon codes case-insensitively and stores the code as the customer typed it, so look it
            // up the same way. Codes that differ only in case can coexist on PostgreSQL, so check every match.
            $coupons = (new Query())
                ->select(['code', 'discountId'])
                ->from(Table::COUPONS)
                ->where(Db::parseParam('code', Db::escapeParam($order->couponCode), caseInsensitive: true))
                ->all();

            // Without a store, Commerce uses the current site's, which in the control panel is the primary site's store
            $discounts = Commerce::getInstance()->getDiscounts()->getAllDiscounts($order->storeId);

            foreach ($coupons as $coupon) {
                // Use Commerce's own comparison, as database collations can also match accents or trailing spaces
                if (strcasecmp($coupon['code'], $order->couponCode) !== 0) {
                    continue;
                }

                $discount = $discounts->firstWhere('id', $coupon['discountId']);

                if ($discount && $discount->stopProcessing && $this->_isDiscountApplied($order, $discount)) {
                    return [];
                }
            }
        }

        // Raise the 'afterVoucherAdjustmentsCreated' event
        $event = new VoucherAdjustmentsEvent([
            'order' => $order,
            'giftVoucherCodes' => $giftVoucherCodes,
            'adjustments' => $adjustments,
        ]);

        $this->trigger(self::EVENT_AFTER_VOUCHER_ADJUSTMENTS_CREATED, $event);

        if (!$event->isValid) {
            return [];
        }

        return $event->adjustments;
    }


    // Private Methods
    // =========================================================================

    private function _getAdjustment(Order $order, Code $voucherCode): bool|OrderAdjustment
    {
        // If no attached voucher, or it isn't on the current site or in the order's store, discard
        if (!GiftVoucher::$plugin->getCodes()->canUseCode($voucherCode, $order)) {
            return false;
        }

        //preparing model
        $adjustment = new OrderAdjustment();
        $adjustment->type = self::ADJUSTMENT_TYPE;
        $adjustment->name = $voucherCode->getVoucher()->title;
        $adjustment->orderId = $order->id;
        $adjustment->sourceSnapshot = $voucherCode->attributes;
        $adjustment->description = Craft::t('gift-voucher', 'Gift Voucher discount using code {code}', [
            'code' => $voucherCode->codeKey,
        ]);

        $availableAmount = GiftVoucher::$plugin->getReservations()->getAvailableAmount($voucherCode, $order);

        // Include this order's own hold so a safe payment retry keeps the same discount.
        if ($availableAmount <= 0) {
            return false;
        }

        // Check for expiry date
        $today = new DateTime();

        if ($voucherCode->expiryDate && $voucherCode->expiryDate->format('Ymd') < $today->format('Ymd')) {
            return false;
        }

        // Make sure we don't go negative - also taking into account multiple vouchers on one order
        if ($this->_orderTotal < $availableAmount) {
            $adjustment->amount = $this->_orderTotal * -1;
        } else {
            $adjustment->amount = $availableAmount * -1;
        }

        $this->_orderTotal = $this->_removeRemainder($this->_orderTotal + $adjustment->amount, $order);

        return $adjustment;
    }

    private function _isSavedAsCompleted(Order $order): bool
    {
        // Commerce sets `isCompleted` before its `beforeCompleteOrder` event, and saves it afterwards.
        return (new Query())
            ->from(Table::ORDERS)
            ->where(['id' => $order->id, 'isCompleted' => true])
            ->exists();
    }

    private function _getCompletedOrderAdjustments(Order $order): array
    {
        $adjustments = [];

        // Use the value of permanently deleted codes first, as it's the only value a reduced order can't return.
        foreach (GiftVoucher::$plugin->getReservations()->getDeletedCodeAdjustments($order) as $adjustment) {
            $adjustment->amount = min($adjustment->amount * -1, $this->_orderTotal) * -1;

            $this->_orderTotal = $this->_removeRemainder($this->_orderTotal + $adjustment->amount, $order);

            $adjustments[] = $adjustment;
        }

        foreach (GiftVoucher::$plugin->getReservations()->getOrderCodes($order) as $orderCode) {
            $voucherCode = $orderCode['code'];

            // The voucher may have been deleted since, or belong to another site. Prefer the order's site, then the rest of
            // its store, so the discount keeps the name it had at checkout.
            $siteIds = [$order->orderSiteId, ...$order->getStore()->getSites()->filter()->pluck('id')->all()];
            $voucher = $voucherCode->voucherId
                ? Voucher::find()->id($voucherCode->voucherId)->site('*')->unique()->preferSites($siteIds)->status(null)->trashed(null)->one()
                : null;

            // Expiry, voucher and balance checks don't apply, as this value already left the code at checkout.
            $adjustment = new OrderAdjustment();
            $adjustment->type = self::ADJUSTMENT_TYPE;
            $adjustment->name = $voucher->title ?? Craft::t('gift-voucher', 'Gift Voucher');
            $adjustment->orderId = $order->id;
            $adjustment->sourceSnapshot = $voucherCode->attributes;
            $adjustment->description = Craft::t('gift-voucher', 'Gift Voucher discount using code {code}', [
                'code' => $voucherCode->codeKey,
            ]);

            // Keep the same limit as checkout, so a reduced order isn't taken below zero.
            $adjustment->amount = min($orderCode['amount'], $this->_orderTotal) * -1;

            $this->_orderTotal = $this->_removeRemainder($this->_orderTotal + $adjustment->amount, $order);

            $adjustments[] = $adjustment;
        }

        return $adjustments;
    }

    private function _isDiscountApplied(Order $order, Discount $discount): bool
    {
        // Commerce keeps a coupon on an order that doesn't meet its discount's minimums or items, and skips the discount.
        // Look for what it took off, as a discount can also match the order and find no item it can apply to.
        foreach ($order->getAdjustments() as $adjustment) {
            if ($adjustment->type === DiscountAdjuster::ADJUSTMENT_TYPE && (int)($adjustment->sourceSnapshot['discountUseId'] ?? 0) === (int)$discount->id) {
                return true;
            }
        }

        // Free shipping leaves no adjustment, as Commerce doesn't add the shipping cost in the first place. Commerce checks
        // for it before the order has any adjustments, so do the same, as a discount can have conditions on the totals.
        $adjustments = $order->getAdjustments();
        $order->setAdjustments([]);

        try {
            return $this->_hasFreeShipping($order, $discount);
        } finally {
            $order->setAdjustments($adjustments);
        }
    }

    private function _hasFreeShipping(Order $order, Discount $discount): bool
    {
        $discountsService = Commerce::getInstance()->getDiscounts();

        if ($discount->hasFreeShippingForOrder) {
            return $order->hasShippableItems() && $discountsService->matchOrder($order, $discount);
        }

        if ($discount->hasFreeShippingForMatchingItems) {
            foreach ($order->getLineItems() as $lineItem) {
                if ($lineItem->getIsShippable() && $discountsService->matchLineItem($lineItem, $discount, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function _getItemTotalWithoutShipping(Order $order): float
    {
        $itemTotal = $order->getItemTotal();

        foreach ($order->getAdjustments() as $adjustment) {
            if ($adjustment->type === 'shipping' && $adjustment->lineItem) {
                $itemTotal -= $adjustment->amount;
            }

            // A tax rate on the order's total or shipping adds its tax to the order, not to a line item.
            if ($adjustment->type === 'tax' && !$adjustment->included && !$adjustment->lineItem) {
                $itemTotal += $adjustment->amount;
            }

            // Commerce removes tax included in the order's total with a discount on the order, not on a line item.
            if ($adjustment->type === 'discount' && !$adjustment->lineItem && ($adjustment->sourceSnapshot['taxable'] ?? null) === TaxRate::TAXABLE_ORDER_TOTAL_PRICE) {
                $itemTotal += $adjustment->amount;
            }
        }

        return $itemTotal;
    }

    /**
     * Adding floats can leave a tiny remainder, like 1.8E-15, on an order that's fully covered. The next voucher would
     * then get an adjustment for it, and Commerce can't read an amount in that format. Before 5.3.13, Commerce adds up
     * adjustments as floats, and that remainder can be what brings its own total to exactly 0, so it has to stay.
     */
    private function _removeRemainder(float $amount, Order $order): float
    {
        $commerce = Commerce::getInstance();

        if (version_compare($commerce->getVersion(), '5.3.13', '<')) {
            return $amount;
        }

        // Codes are saved with two decimal places, even for a currency that has fewer.
        $decimals = max($commerce->getCurrencies()->getSubunitFor($order->currency), 2);

        return round($amount, $decimals) == 0 ? 0.0 : $amount;
    }
}
