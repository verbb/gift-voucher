# Displaying in Your Cart
To show vouchers in your cart, you may want to treat them differently to other products.

```twig
<form method="post" action="">
    {{ actionInput('commerce/cart/update-cart') }}
    {{ csrfInput() }}

    <table>
        <thead>
            <tr>
                <th>Product</th>
                <th>Qty</th>
                <th>Price</th>
            </tr>
        </thead>
        <tbody>
            {% for item in cart.lineItems %}
                <tr>
                    <td>
                        {{ item.description }}: {{ item.sku }}
                    </td>
                    <td>
                        <input type="number" name="lineItems[{{ item.id }}][qty]" min="0" value="{{ item.qty }}">
                    </td>
                    <td>
                        Price: {{ item.price | commerceCurrency(cart.currency) }}
                    </td>
                </tr>
            {% endfor %}
        </tbody>
    </table>

    <button type="submit">Update Cart</button>
</form>
```

The above shows a very simplified output of your cart items. To add special handling for Gift Vouchers, we can check if a line item is a Gift Voucher or not.

```twig
{% for item in cart.lineItems %}
    <tr>
        <td>
            {{ item.description }}: {{ item.sku }}

            {% if craft.giftVoucher.isVoucher(item) %}
                {# Maybe output the custom message we added to the voucher #}
                To: {{ item.options.to ?? '' }}

                {# The price already includes a custom amount, if they entered one #}
                Price: {{ item.price | commerceCurrency(cart.currency) }}<br>
            {% endif %}
        </td>
    </tr>
{% endfor %}
```

Here, we're checking if the line item is a Gift Voucher, and then showing some content specifically for Gift Vouchers.

## Updating Line Item Options
Commerce replaces all of a line item's options when you update any of them. If your form changes one option, include the others as well, or they're removed from the cart. That applies to a custom amount and to anything you collected when the voucher was added, such as a message.

For example, let's say we want to allow users to modify the "To" line item option on the cart:

```twig
{% for item in cart.lineItems %}
    <tr>
        <td>
            {{ item.description }}: {{ item.sku }}

            {% if craft.giftVoucher.isVoucher(item) %}
                <input type="text" name="lineItems[{{ item.id }}][options][to]" value="{{ item.options.to ?? '' }}">
            {% endif %}
        </td>
    </tr>
{% endfor %}
```

This form would remove every other option, including `amount`. A custom amount voucher would then be worth 0, so the whole update is refused. The easiest method is to include them all again as `hidden` inputs.

```twig
{% for item in cart.lineItems %}
    <tr>
        <td>
            {{ item.description }}: {{ item.sku }}

            {% if craft.giftVoucher.isVoucher(item) %}
                {# Allow users to update the "To" value #}
                <input type="text" name="lineItems[{{ item.id }}][options][to]" value="{{ item.options.to ?? '' }}">

                {# Keep every other option, including the custom amount #}
                {% for name, value in item.options|withoutKey('to') %}
                    {{ hiddenInput("lineItems[#{item.id}][options][#{name}]", value) }}
                {% endfor %}
            {% endif %}
        </td>
    </tr>
{% endfor %}
```

The loop covers options with a single value. An option that holds a list, such as a group of checkboxes, needs an input for each of its entries.
