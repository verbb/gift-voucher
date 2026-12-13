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
use craft\commerce\base\AdjusterInterface;
use craft\commerce\db\Table;
use craft\commerce\elements\Order;
use craft\commerce\models\OrderAdjustment;

use DateTime;

class GiftVoucherAdjuster extends Component implements AdjusterInterface
{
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

        if ($settings->includeShipping) {
            $this->_orderTotal = $order->getTotalPrice();
        } else {
            $this->_orderTotal = $this->_getItemTotalWithoutShipping($order);
        }

        // Code storage controls the cart UI; durable reservations protect the value once payment starts.
        $giftVoucherCodes = GiftVoucher::$plugin->getCodeStorage()->getCodeKeys($order);

        if (!$giftVoucherCodes || count($giftVoucherCodes) == 0) {
            // Code storage is cleared once an order completes, so rebuild a completed order's vouchers from the value
            // it holds or has already redeemed. Otherwise recalculating it in the control panel drops value the codes
            // have already given up.
            if ($order->isCompleted) {
                return $this->_getCompletedOrderAdjustments($order);
            }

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

            $discounts = Commerce::getInstance()->getDiscounts()->getAllDiscounts();

            foreach ($coupons as $coupon) {
                // Use Commerce's own comparison, as database collations can also match accents or trailing spaces
                if (strcasecmp($coupon['code'], $order->couponCode) !== 0) {
                    continue;
                }

                $discount = $discounts->firstWhere('id', $coupon['discountId']);

                if ($discount && $discount->stopProcessing) {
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
        // If no attached voucher, discard
        if (!$voucherCode->getVoucher()) {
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

        $this->_orderTotal += $adjustment->amount;

        return $adjustment;
    }

    private function _getCompletedOrderAdjustments(Order $order): array
    {
        $adjustments = [];

        foreach (GiftVoucher::$plugin->getReservations()->getOrderCodes($order) as $orderCode) {
            $voucherCode = $orderCode['code'];

            // The voucher may have been deleted since, or belong to another site.
            $voucher = $voucherCode->voucherId
                ? Voucher::find()->id($voucherCode->voucherId)->site('*')->unique()->preferSites([$order->orderSiteId])->status(null)->trashed(null)->one()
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
            $adjustment->amount = min($orderCode['amount'], max($this->_orderTotal, 0)) * -1;

            $this->_orderTotal += $adjustment->amount;

            $adjustments[] = $adjustment;
        }

        return $adjustments;
    }

    private function _getItemTotalWithoutShipping(Order $order): float
    {
        $itemTotal = $order->getItemTotal();

        foreach ($order->getAdjustments() as $adjustment) {
            if ($adjustment->type === 'shipping' && $adjustment->lineItem) {
                $itemTotal -= $adjustment->amount;
            }
        }

        return $itemTotal;
    }
}
