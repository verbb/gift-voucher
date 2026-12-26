# Voucher Codes

## Overview
Voucher codes are unique codes generated automatically after the purchase of a voucher. You can add these manually through the control panel at any time, with the code generating automatically for you. To create many codes at once, use **Bulk Generate Codes**. If you leave **Expiry Date** blank, there or on a single new code, the code gets the default from the **Voucher Expiry** setting.

Codes for an order are generated once, when the order is completed. Don't edit voucher line items on a completed order. Adding a voucher or raising its quantity in the control panel generates no extra code, even when the customer pays the difference. To give a customer more value after their order is complete, add a code manually or raise an existing code's **Current Amount**.

On a multi-site install, a code works on every site of a store, as long as its voucher is on at least one of them.

Control panel users need the **Manage codes** permission to view, list, or export voucher codes.

The overview provides a list of all codes and their details listed below:

![Gift Voucher codes in the control panel](../../screenshots/code-index.png)

- **Code** - The generated voucher code that is used when redeeming the voucher.
- **Voucher** - A link to the associated voucher product the code is generated for.
- **Voucher Type** - A link to the associated voucher type the code is generated for.
- **Order** - If the voucher was purchased and not generated manually, this will show a link to the order where the voucher was purchased.
- **Current Amount** - What's left on the code. This is 0 once it has been fully redeemed.
- **Expiry Date** - If set, the expiry date shows the date when the voucher expires. The voucher code can still be used on the same date of expiry.

## Edit
In the case that a voucher code has expired and was not used, you can change the **Expiry Date** to make it valid again. You can also adjust the **Current Amount**, which can't go below the amount held by active checkouts. The current amount can go above the **Original Amount**, so you can top up a code when a customer adds value to their gift card.

![Editing a gift voucher code](../../screenshots/code-editor.png)

Every code needs a **Voucher**. You can change it at any time, even on a code a customer bought. You may need to if its original voucher has been deleted.

To copy a code, choose **Save as a new code** from the menu beside **Save**. It doesn't copy addresses, Matrix entries shown as cards or in an index, or any fields you can't see or edit, so check the new code for anything that's missing.

The right-hand sidebar shows the settings and associated data for this voucher code:

- **Expiry Date** - The last day the code can be used. Leave it blank if the code doesn't expire.
- **Enabled** - Whether customers can use the code.
- **Voucher** - The voucher the code is generated for.
- **Voucher Type** - The voucher type the code is generated for.
- **Order** - The order where the voucher was purchased.

## Delete or Disable a Code
You can delete any code, including one a customer has paid for, and they can't use it afterwards. Check the **Order** column before deleting codes in bulk. To stop a code being used without deleting it, turn off **Enabled** on its page.

A code with value held by an active checkout can't be deleted until the hold is released or its order is complete.

To bring back a deleted code, choose **Trashed** from the status menu above the list of codes, select the code and choose **Restore**. Craft permanently deletes trashed codes after 30 days by default.
