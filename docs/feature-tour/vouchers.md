# Vouchers
Vouchers are very similar to Commerce Products, and in fact are [purchasables](https://docs.craftcms.com/commerce/v2/purchasables.html), allowing it to make use of many core Commerce functions. You should treat it like a regular Product, with a few handy extras.

## Create a Voucher
Go to the main section for Gift Voucher in your control panel main menu. This will list all the vouchers you've created.

:::tip
Before you can create vouchers, you'll first need to set up a [Voucher Type →](docs:feature-tour/voucher-types).
:::

Each field is fairly self-explanatory, but the following fields are available for vouchers.

- **Title** - Give this voucher a meaningful name. This will be shown to the customer.
- **Enabled** - Allow the voucher to be shown on the front-end of your site or not.
- **Delete** - Delete this voucher. Codes for a deleted voucher keep their amount, but customers can't redeem them. Restore the voucher from the trash, or give each code another voucher on its edit page, to make them redeemable again. To restore it, choose **Trashed** from the status menu above the list of vouchers, select the voucher and choose **Restore**. If another product or voucher has taken its SKU in the meantime, a number is added to the end of the restored voucher's SKU.
- **Slug** - The slug forms part of the URL for this voucher.
- **Tax Category** - Select a tax category for this voucher. You can set up more categories in your _Craft Commerce Settings_. This will not appear unless you have more than one. If a customer has included tax removed, they pay less for the voucher but its code is still worth the full price. To avoid this, give vouchers a tax category without an included tax rate. This doesn't help with a rate on the order total, which applies to every category.
- **Shipping Category** - Select a shipping category for this voucher. You can set up more categories in your _Craft Commerce Settings_. This will not appear unless you have more than one.
- **SKU** - A mandatory field for any product. You can set up an **Automatic SKU Format** in your _Voucher Types_ settings. More details in the [Voucher Type →](docs:feature-tour/voucher-types) section.
- **Custom amount** - You can enable a custom amount for vouchers, which allows the customer purchasing this voucher to set its value. Be aware that you have to tweak your front-end templates for [Custom Amounts →](docs:feature-tour/custom-amounts).
- **Price** - Provide the amount this voucher should provide off of the total customer order.

Commerce pricing rules don't change what customers pay for a voucher, even a rule that selects the voucher by name. A store that still has Commerce sales from before pricing rules can discount vouchers with those sales. The code the customer receives is still worth the voucher's full price.

Once you've created your first voucher, you'll want to show it to your customers. To do this, you'll need to implement some template code. Start with our [Template Guide →](docs:template-guides/single-voucher).
