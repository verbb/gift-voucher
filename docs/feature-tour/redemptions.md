# Redemptions

## Partial Redemption
A voucher code contributes its available balance towards an eligible order. If the order exceeds that balance, the customer pays the difference.

If the eligible order amount is less than the balance, only that amount is redeemed. Vouchers continue to be redeemable with the remaining amount until the expiry date is reached.

## Paying the Difference Through a Payment Gateway
Some payment gateways send the provider the details of the order along with the amount to pay, and the provider can refuse the payment if the two don't add up. A voucher lowers the amount to pay with its own `voucher` adjustment, which two gateways don't include in the details.

For **PayPal Checkout**, turn off **Send cart information to PayPal when making transactions?** in the gateway's settings. PayPal is still sent the amount to pay, without the list of items.

For **Mollie**, only Klarna is sent the details. Don't offer Klarna while a voucher covers part of the order. In your payment form, pass Mollie's `getPaymentFormHtml()` a list of payment methods without Klarna, where `gateway` is your Mollie gateway:

```twig
{% set voucherAdjustments = cart.adjustments|filter(adjustment => craft.giftVoucher.isVoucherAdjustment(adjustment)) %}
{% set paymentMethods = gateway.fetchPaymentMethods() %}

{% if voucherAdjustments is not empty %}
    {% set paymentMethods = paymentMethods|filter(method => method.id != 'klarna') %}
{% endif %}

{% namespace gateway.handle|commercePaymentFormNamespace %}
    {{ gateway.getPaymentFormHtml({ paymentMethods: paymentMethods })|raw }}
{% endnamespace %}
```

If you use another gateway that sends the details of the order, make a test payment for an order that's only partly covered by a voucher before you go live.

## Redemption Tracking
Redemptions are also tracked every time a voucher code is used in an order. A record with the associated code, order and amount is created, which can be viewed from a single voucher code page in the control panel.

## Checkout Holds

Gift Voucher holds the applied value when an order starts payment. The hold prevents another checkout from spending the same value while a direct or off-site payment is still being resolved. When the order completes, the hold becomes a redemption. An explicit declined payment releases the hold so the value becomes available again.

If a customer changes their cart or removes the code while a payment is still open, the original amount stays held. When the order completes, anything it didn't use goes back to the code. If the voucher now covers more of the cart, the extra is held when they start another payment.

A missing callback, network error or abandoned browser does not prove that a payment failed, so these holds do not expire automatically. Open the voucher code in the control panel to review its active holds. A completed order can retry redemption from this screen. Before you use **Release**, check every failed or open transaction on the order in the gateway and confirm that none of them can still succeed. The hold only shows one of them.

When a payment fails without a clear answer from the gateway, its hold is marked **Needs review**. Some gateways report a declined card this way. The customer can still pay for the same cart, but the value can't be used on another order unless you release it.

If a request stops while it's contacting the gateway, Commerce may not save a transaction. The hold then has no transaction beside it, and the customer can't pay for that cart until you release the hold. Look for the payment in the gateway first, and if it went through, refund it there before you release the hold.

## Editing a Completed Order

When you reduce a completed order in the control panel, such as by lowering a line item's quantity, use Commerce's **Recalculate order** option and save the order. If the new total is lower than the voucher amount redeemed, Gift Voucher lowers the redemption to match and returns the difference to the code's **Current Amount**. For example, if 15.13 was redeemed and the order now comes to 7.57, the code gets 7.56 back. The value is returned even if the code has expired, but the expiry date doesn't change.

Value is only ever returned. If you raise the order again later, the voucher stays at its reduced amount and the customer owes the rest, because the returned value may already have been spent on another order. If you raise the voucher yourself with Commerce's **Edit adjustments** option, anything above what the code was charged for the order is taken off again when you save it.

Refunding a payment in Commerce doesn't change the voucher adjustment, so it doesn't return any value to the code. To do that without changing the order, raise the code's **Current Amount** yourself.
