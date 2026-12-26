# Custom Amounts

You can enable a custom amount for vouchers, which allows the customer purchasing the voucher to set its value. Enable the **Custom amount?** option in the control panel for the voucher you want to support this.

You'll also need to update your front-end templates to allow customers to enter an amount when adding the voucher to their cart:

```twig
{% if voucher.customAmount %}
    <input type="number" name="options[amount]" min="0.01" step="0.01" placeholder="Amount" required>
{% endif %}
```

Use a `number` field, as it always sends the amount in the format Gift Voucher reads, such as `12.50`. An amount like `12,50` or `$50` is refused with an error on the line item. A blank, zero or negative amount is refused in the same way, unless the voucher has a price from your own code. `min` and `required` let the browser catch those before the form is sent.

For a full single voucher template example, see the [Single Voucher](docs:template-guides/single-voucher) guide.
