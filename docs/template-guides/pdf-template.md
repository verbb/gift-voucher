# PDF Template
You can create PDFs for your gift vouchers, using a template that you have total control over.

Start by ensuring you've set up the **Voucher PDF Template** under the [General Settings](docs:get-started/installation-setup) for Gift Voucher.

Also check out [Configuration](docs:get-started/configuration) for more options to adjust your PDF.

## Create a Link for Customers to Download
Next, you'll want to produce an actual link for your customer to download their PDF voucher. In most cases, this will be on the order summary page, an email, or both.

For example, on our order summary template (`shop/customer/order.html`), we have the following code looping through line items for the order. Only gift vouchers have a PDF, so other products are left out.

```twig
{% for item in order.lineItems %}
    {% if craft.giftVoucher.isVoucher(item) %}
        <a href="{{ craft.giftVoucher.getPdfUrl(item) }}">Download Gift Voucher</a>
    {% endif %}
{% endfor %}
```

This will output an anchor tag with a link to the gift voucher. You can also render all vouchers in a single PDF, as opposed to each line item as a separate PDF. To do that, change the template call to:

```twig
<a href="{{ craft.giftVoucher.getOrderPdfUrl(order) }}">Download All Gift Vouchers</a>
```

The URL for a line item will look something like this. The URL for the whole order is the same without `lineItemUid`.

`https://mysite.local/actions/gift-voucher/downloads/pdf?number=ba018a32b43cfef51c031f61ec4d2c48&lineItemUid=5c2f6a0e-8d1b-4f0c-9a53-2e7b1c4d9f60&site=default`

This URL will be using the template you have defined under the Gift Voucher plugin settings.

On a multi-site install, the link names the order's site. The template renders as if it were on that site, so `currentSite`, globals and the voucher's content all come from there.

### Additional Parameters
You may find the additional parameters useful, especially during testing and development of these templates. Add one of these to the end of the URL above.

- `&attach=false` - Add this to not force the PDF to download. Instead, it'll be rendered inside the browser window. This will still render as a PDF and is useful for debugging layout issues.
- `&format=plain` - Produces the same template as HTML, as opposed to PDF. Again, useful for debugging layout issues, or quickly prototyping layouts.

## Template Variables
In the template itself, you'll have access to the following Twig variables:

### Order
The parent order that this voucher was purchased from. This is empty for codes that weren't purchased, such as those created in the control panel.

### Codes
A collection of [Codes](docs:reference/code). Depending on if you are using the functionality to show all vouchers for the order, or just per line item will dictate the amount of models in this collection.

## Custom Fields
If you have added any custom fields to your Code field layout (in the Gift Voucher plugin settings), you can also use those custom fields in your templates.

```twig
{% for code in codes %}
    {{ code.currentAmount | currency(order.currency ?? craft.commerce.paymentCurrencies.getPrimaryPaymentCurrencyIso()) }}
    {{ code.voucher.title ?? 'Gift Voucher' }}

    {# A custom plain text field with the handle `message` #}
    {{ code.message }}
{% endfor %}
```

Make sure you follow our [guide](docs:template-guides/single-voucher) for adding custom fields to vouchers when adding them to the cart. Otherwise, your custom fields won't have any content when codes are generated.

Always give the `currency` filter a currency, as above. Without one, it uses the currency of the site's language, which can be different from your store's.

## Example Template
Below we've prepared a ready-to-go template, complete with provided CSS to get you started quickly.

The template uses Helvetica, which can't print emoji or some scripts, such as Hebrew and Arabic. They show as question marks in the PDF. If your customers might use them in a message, choose a font that supports them and check the PDF it makes.

```twig
<html>
<head>
    <meta http-equiv="content-type" content="text/html; charset=utf-8" />
    <style>
        html {
            margin-top: 0in !important;
            margin-left: 0in !important;
        }

        @page {
            margin: 0px;
        }

        body {
            font-family: Helvetica, Arial, sans-serif;
            font-size: 13px;
            line-height: 1.4em;
            margin: 0px;
        }

        .voucher {
            width: 8in;
            height: 3.77in;
            position: relative;
        }


        .voucher-img {
            max-width: 100%;
            height: auto;
            position: relative;
        }

        .field-amount {
            position: absolute;
            top: 178px;
            right: 337px;
            color: #fff;
            font-size: 57px;
            font-weight: bolder;
            width: 155px;
            height: 156px;
            line-height: 57px;
            text-align: center;
        }

        .field-amount span {
            position: absolute;
            top: 50%;
            left: 0;
            width: 100%;
            margin-top: -25px;
        }

        .field-content {
            position: absolute;
            width: 40%;
            right: 10px;
            top: 48px;
            text-align: center;
        }

        .demo-title {
            font-size: 35px;
            font-weight: lighter;
            line-height: 1;
        }

        .demo-p {
            font-size: 16px;
            font-weight: normal;
            margin-top: 10px;
        }

        .field-code {
            padding: 15px;
            border: 1px dotted;
            margin: 35px 0 15px;
            font-size: 20px;
            font-weight: bold;
        }

        .field-expiry {
            padding: 8px 13px;
            background: #eee;
        }

        .field-customer {
            margin-top: 20px;
        }
    </style>
</head>

<body>

{% for code in codes %}
    <div class="voucher">
        <img class="voucher-img" src="https://assets.verbb.io/plugins/gift-voucher/gift-card-img.jpg" />

        <div class="field-amount">
            <span>{{ code.currentAmount | currency(order.currency ?? craft.commerce.paymentCurrencies.getPrimaryPaymentCurrencyIso(), [], [], true) }}</span>
        </div>

        <div class="field-content">
            <div class="demo-title">{{ code.voucher.title ?? 'Gift Voucher' }}</div>
            <div class="demo-p">Check out our awesome range on our online store today.</div>

            <div class="field-code">{{ code.codeKey }}</div>

            {% if code.expiryDate %}
                <div class="field-expiry">Valid from {{ code.dateCreated | date("M j, Y") }} to {{ code.expiryDate | date("M j, Y") }}</div>
            {% endif %}

            {% if order and order.customer %}
                <div class="field-customer">Gifted by {{ order.customer.fullName ?: order.customer.email }}</div>
            {% endif %}
        </div>
    </div>
{% endfor %}

</body>
</html>
```

The above will produce a design similar to the below, which we of course encourage you to change to your needs!

![An example generated gift voucher PDF](../../screenshots/voucher-template.png)
