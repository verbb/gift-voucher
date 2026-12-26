<?php
namespace verbb\giftvoucher\adjusters;

use craft\base\Component;

use craft\commerce\base\AdjusterInterface;
use craft\commerce\elements\Order;
use craft\commerce\helpers\Currency;

/**
 * Runs after every other adjuster and trims voucher adjustments that would leave the order total below the least the
 * customer can pay, which is zero, or the shipping cost with Commerce's Shipping strategy for the minimum total price.
 *
 * The voucher adjuster sizes each voucher against the order total at the point it runs. With the default `beforeTax`
 * placement, Commerce's tax adjuster runs afterwards and can still lower the total, for example by removing included
 * tax for an address outside the tax zone, or for a valid VAT ID. Without this, the voucher would cover (and the code
 * would be debited for) tax the customer no longer pays.
 */
class GiftVoucherLimitAdjuster extends Component implements AdjusterInterface
{
    // Public Methods
    // =========================================================================

    public function adjust(Order $order): array
    {
        // Use the raw total, as the total price never shows an amount below the store's minimum.
        $excess = Currency::round(GiftVoucherAdjuster::getMinimumTotal($order) - $order->getTotal(), $order->currency);

        if ($excess <= 0) {
            return [];
        }

        // Later codes only cover what earlier ones left, so give value back from the last voucher adjustment first.
        // The adjustments are changed in place, as an adjuster can only add new adjustments, and the reservation
        // ledger needs each code's adjustment to hold the amount actually redeemed.
        $voucherAdjustments = array_filter($order->getAdjustments(), function($adjustment) {
            return $adjustment->type === GiftVoucherAdjuster::ADJUSTMENT_TYPE && !$adjustment->included && $adjustment->amount < 0;
        });

        foreach (array_reverse($voucherAdjustments) as $adjustment) {
            $reduction = min($excess, $adjustment->amount * -1);

            $adjustment->amount = $this->_round($adjustment->amount + $reduction, $order);
            $excess = $this->_round($excess - $reduction, $order);

            if ($excess <= 0) {
                break;
            }
        }

        return [];
    }


    // Private Methods
    // =========================================================================

    /**
     * Subtracting floats can leave a tiny remainder, like 1.8E-15, which `Currency::round()` throws on. PHP's `round()`
     * isn't used for other amounts, as it can round a float just under half a yen down where Commerce rounds it up.
     */
    private function _round(float $amount, Order $order): float
    {
        return round($amount, 4) == 0 ? 0.0 : Currency::round($amount, $order->currency);
    }
}
