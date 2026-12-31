# Changelog

## Unreleased

### Changed
- Updated Craft API usage to avoid deprecated calls.

## 4.3.0 - 2026-12-28

### Added
- Added a **Restore** action for trashed vouchers and voucher codes.

### Changed
- Now requires Craft Commerce `5.2.9+`.
- Changed voucher type sources to use the voucher type's UID instead of its ID (`voucherType:<uid>`). Custom code that uses the old key, such as `$event->sources['voucherType:5']` in an `EVENT_REGISTER_SOURCES` listener or code that sets default columns, needs to use `$event->sources['voucherType:<uid>']`.
- Run this update first on the environment where your fields and sources were set up, then deploy its project config. Afterwards, check any Gift Vouchers and Gift Voucher Codes fields that are limited to a voucher type.
- Voucher codes now work on every site of a store that has their voucher, even where the voucher type isn't enabled for the site. They used to be refused, or lose their discount. `code.voucher` returns the voucher on those sites, where it used to return `null`.
- Vouchers in a store other than the primary one now use that store's shipping category with the same handle as the voucher's, where they used to use its default category. This can change the shipping charged for vouchers in those stores.
- Downloaded voucher PDFs now use the site the order was placed on instead of the primary site. That covers the whole template, including `currentSite`, globals and the store's currency.
- Vouchers with a custom amount are now refused with an error on the line item when their price is $0, such as when the amount is blank, zero or negative. Vouchers that your own code gives a price still work without an amount. Sites with their own listener for Commerce's `beforeLineItemsRefreshed` or `afterLineItemsRefreshed` order events aren't checked, as the price isn't known until those have run. A cart that already has a $0 custom amount voucher can't be updated or paid for until every one is given an amount or removed in the same update, or the cart is cleared with `clearLineItems`.
- Duplicated vouchers are now disabled with a blank SKU, and need a SKU of their own before they can be enabled. Custom code that duplicates a voucher and then sets its SKU now needs to enable it as well.
- Voucher types and the General settings can't be saved while their field layout has two fields with the same handle. The error names the handle to change.
- Changed saving a code so a new `currentAmount` applies the difference from the amount it was loaded with.
- Changed the `gift-voucher/vouchers/delete` action, which now requires permission to edit one of the voucher's sites, as saving a voucher already does.
- `VoucherType::getCpEditUrl()` now returns `null` for users who can't edit voucher types.
- Reducing a completed order now returns the voucher value it no longer uses to the code, and lowers the redemption to match, when the order is recalculated and saved. A voucher on a completed order can't be raised above what its code was charged, so any difference shows as owing. Orders already reduced on 4.2.0 are updated the next time they're recalculated and saved, so if you've raised a code's balance by hand for one of those orders, check it afterwards. ([#157](https://github.com/verbb/gift-voucher/issues/157))
- Updated Plugin Kit to 2.6.2 and the frontend build toolchain to Vite 8.4.6.

### Fixed
- Fixed payments being refused on a completed order that had been reduced below the voucher amount redeemed on it. ([#157](https://github.com/verbb/gift-voucher/issues/157))
- Fixed orders not completing after an off-site payment was taken, when the gift voucher on the cart had changed while the payment was open. Any difference shows as owing on the order. Commerce's paid event has already run by then, so check for an outstanding balance if you ship goods or issue licences from it.
- Fixed carts with a gift voucher not being payable after another plugin or module refused a payment.
- Fixed customers being unable to pay for an order with a gift voucher after the gateway reported an earlier off-site payment as failed or expired by webhook.
- Fixed carts with a gift voucher not being payable after a payment stopped before it reached the gateway.
- Fixed customers being unable to try another card for an order with a gift voucher, when the gateway reported a declined card as an error (such as saved cards with Stripe).
- Fixed customers being unable to pay after leaving an off-site payment and changing the gift voucher or items on their cart.
- Fixed an unexplained server error when marking an order as completed in the control panel, when an unfinished payment was still holding gift voucher value.
- Fixed recalculating a completed order removing its voucher and returning the value, or covering more than was redeemed, when the code was still in the customer's session.
- Fixed recalculating a completed order removing its voucher when the code had been permanently deleted, and payments on those orders being refused.
- Fixed voucher codes being applied alongside a coupon that stops further discounts, when staff add a code to, or recalculate, a cart from another store in the control panel.
- Fixed an error when applying another voucher code to an order that's already fully covered, on Commerce 5.3.13 and later.
- Fixed an error that could occur when the included tax that Commerce removes from an order is the same amount as its last voucher.
- Fixed voucher codes being charged for shipping that customers still had to pay, when Commerce's **Minimum Total Price Strategy** is set to Shipping.
- Fixed voucher codes being charged for included tax that Commerce removes from the whole order, when `includeShipping` is off and `registerAdjuster` is `afterTax`.
- Fixed voucher codes not covering tax charged on the whole order when `includeShipping` is off and `registerAdjuster` is `afterTax`.
- Fixed voucher codes not being applied when the cart has a coupon that stops further discounts but doesn't give one, such as when its minimum spend isn't met.
- Fixed gift voucher codes added or removed in the control panel not changing the discount on a cart that was paid but failed to complete, and a removed code still being redeemed.
- Fixed customers not being able to remove a voucher code from their cart after it was disabled or deleted.
- Fixed voucher codes not being added or removed when a storefront form included an `orderId` parameter. It's now ignored, and the current cart is always used.
- Fixed saving a voucher code in the control panel undoing a redemption, or value returned to the code, that happened while its page was open. If staff changed the amount as well, they're now asked to check it first.
- Fixed `resave/gift-voucher-codes`, and custom code that saves a voucher code it loaded earlier, undoing redemptions made since the code was loaded.
- Fixed the Voucher Codes index and cached templates showing a voucher code's old balance after it was redeemed, or had value returned to it.
- Fixed redeeming a voucher code, or returning value to it, not changing its Date Updated.
- Fixed `isCodeKeyUnique()` returning `true` for keys that belong to disabled or deleted codes, which could leave a completed order without its voucher code.
- Fixed the `promotable` voucher query param being ignored, along with `availableForPurchase(false)` and `price(0)`. If a template passes `false` to `availableForPurchase` to list every voucher, leave the param out or pass `null` instead, as `false` now lists only vouchers that aren't available for purchase.
- Fixed `orderId([])` and `lineItemId([])` returning every code instead of none on code queries.
- Fixed generating a code key never finishing when every possible key was already used.
- Fixed new voucher codes not having their default expiry date in events, and losing it if they were saved again in the same request.
- Fixed an error when upgrading to Craft 5 from Gift Voucher 3.0.19 or earlier.
- Fixed Gift Vouchers and Gift Voucher Codes fields, and customised index sources, using the wrong voucher type on environments where voucher type IDs differ.
- Fixed uninstalling Gift Voucher leaving its vouchers and codes in the database, which kept voucher SKUs in use.
- Fixed an error when deleting a Commerce store, or deploying its deletion, if a voucher used one of the store's shipping categories. Those vouchers now move to the primary store's category with the same handle, or its default category. This can change the shipping charged for them.
- Fixed orders in a second store losing their shipping charge when recalculated in the control panel, if they contain a voucher and the store's shipping rules use shipping categories. Orders with only vouchers that were placed before this update can still lose it, if the store has a shipping category with the same handle as the voucher's.
- Fixed a voucher's shipping category being replaced when the voucher is saved in a slideout from another store's site. Vouchers that have already changed need their shipping category chosen again.
- Fixed new vouchers starting with the first tax and shipping category instead of the store's default ones. This can change the tax and shipping charged for vouchers you create from now on. Existing vouchers aren't changed, so if your default categories aren't the first ones, check **Tax** and **Shipping** on each voucher.
- Fixed a voucher's deleted tax or shipping category being replaced by the first one, instead of the store's default, when the voucher was saved from its edit page.
- Fixed coupon codes entered in **Manage gift vouchers** being refused when the order isn't in the primary site's store.
- Fixed an error on a voucher code's edit page, or the wrong amount being shown, when the code was used in a store with a different currency.
- Fixed voucher codes not saving in the control panel, and **Bulk Generate Codes** refusing the voucher, when the voucher isn't on the primary site.
- Fixed vouchers opened from another site's Vouchers index showing, and saving over, the primary site's content.
- Fixed vouchers that aren't on the primary site not being able to be deleted from their edit page.
- Fixed vouchers that aren't on the primary site being left behind when their voucher type was deleted, and keeping their old URLs when its URL format was changed.
- Fixed vouchers being saved with a price of 0 when **Price** was left blank. The form now shows an error instead, unless **Custom amount?** is on. A price of 0 can still be entered.
- Fixed custom voucher amounts that aren't a plain number, such as “12,50” or “$50”, adding a voucher worth nothing to the cart. They're now refused with an error on the line item. A cart that already has one can't be updated or paid for until every such amount is corrected, or its voucher removed, in the same update, or the cart is cleared with `clearLineItems`. If your templates use a text field for the amount, change it to a number field.
- Fixed a request to save an existing voucher without a `price` setting its price to 0. The voucher now keeps its price.
- Fixed the Price column on the Vouchers index showing 0 when editing, and not saving the new price.
- Fixed an error when saving or previewing a voucher with a price that isn't a number, such as `$50`. The form now comes back with the price that was entered and a message beside it.
- Fixed vouchers getting the wrong post date, and sometimes staying off sale for hours, when **Post Date** was left blank and the first save was refused.
- Fixed vouchers being saved with an unfinished automatic SKU, or refused because that SKU was taken, when an earlier save was missing a value the SKU uses or the slug was left blank.
- Fixed vouchers being refused with an "already been taken" SKU error after they'd been duplicated or saved as a new gift voucher. If that's already happening, give the older copy a new SKU or delete it.
- Fixed vouchers keeping their old description in Commerce's **Add a line item** list and searches after their voucher type's **Order Description Format** changed. Existing vouchers are now resaved in the queue when it changes. To update vouchers whose format changed before this release, run `php craft resave/gift-voucher-vouchers`.
- Fixed **Save as a new gift voucher** leaving out cards, addresses and other nested content inside Matrix blocks, and replacing the blocks' text on other sites.
- Fixed **Copy value from site…** doing nothing on the voucher edit page, and tips and warnings that couldn't be dismissed on the voucher and code edit pages.
- Fixed field layout changes being lost without an error when two fields in a voucher type or the code field layout had the same handle.
- Fixed Live Preview for vouchers staying blank when the site is on a different domain from the control panel.
- Fixed Live Preview for vouchers leaving out custom fields.
- Fixed the voucher code edit page showing fields that don't apply to a saved code's voucher, where anything entered was lost.
- Fixed the voucher code edit page not marking the tab that contains an invalid field.
- Fixed changes to an order's Gift Voucher Code field not being saved in the control panel when using order-based code storage. Staff who can edit orders and manage codes can change it until the order is completed.
- Fixed a server error when choosing **Save as a new code** for a voucher code with Matrix blocks.
- Fixed the Voucher Codes search still finding a code by its old voucher's name after it was moved to another voucher. To correct codes that were moved before this release, run `php craft resave/gift-voucher-codes --update-search-index`.
- Fixed the **Download PDF** button being shown for voucher codes that haven't been saved yet, where it always gave an error.
- Fixed the voucher, voucher type and order links on voucher codes leading to an error page for users who can't open them.
- Fixed the Voucher Codes index running extra queries for each code with a disabled, pending or expired voucher, and when showing the Voucher Type column.
- Fixed **Manage gift vouchers** showing a spinner with no error when the window couldn't be loaded or a code couldn't be removed, such as when the customer had already completed the order.
- Fixed the order page not scrolling, and staying hidden from screen readers, after cancelling **Manage gift vouchers** or removing a code in it.
- Fixed **Manage gift vouchers** sometimes missing from an order's settings menu for staff who can edit orders but not delete them.
- Fixed **Manage gift vouchers** opening as a small box with its field and buttons cut off when its contents took more than about half a second to load.
- Fixed the voucher selector being empty, with a JavaScript error, when filtering orders by a gift voucher. ([#123](https://github.com/verbb/gift-voucher/issues/123))
- Fixed the “New voucher” button doing nothing when choosing a voucher on the Bulk Generate Codes page. It now opens the new voucher page in a new tab.
- Fixed an error when showing vouchers as cards on the Vouchers index and in Gift Vouchers fields, which also stopped the Vouchers index loading on phones.
- Fixed voucher PDFs failing, or being left off order emails, when their template uses a custom font and PHP can't write to the `vendor` folder, such as on Craft Cloud. ([#138](https://github.com/verbb/gift-voucher/issues/138))
- Fixed the example PDF template showing voucher amounts in the wrong currency for some site languages. If you've copied it, give its `currency` filter a currency.
- Fixed `Voucher::getPdfUrl()` ignoring its `option` argument. Templates that already pass one will now have it in the link, so check how your PDF template uses it.
- Fixed an error when opening a voucher PDF link with a list of values as its option.
- Fixed voucher PDFs attached to emails using the wrong site's voucher content, such as its title and fields, on Commerce 5.4 and earlier.
- Fixed dates and numbers in downloaded voucher PDFs using another language's format, when something else had formatted one earlier in the request. Dates and numbers in the PDF's filename now always use the format of the site the link is opened on.
- Fixed the Klaviyo Connect integration not sending a voucher's slug and URL with Klaviyo Connect 7.3 and later.
- Fixed an error when applying project config changes that delete a voucher type's only site.
- Fixed an error when rebuilding project config with a voucher type that isn't enabled for every site.
- Fixed an error when adding a site in dev mode with a voucher type that isn't enabled for the primary site.
- Fixed voucher types without a stored field layout not being able to be deleted.
- Fixed the Voucher Types page showing an error on Craft 5.5 and earlier.
- Fixed the Voucher Codes index showing an error and no codes on Craft 5.6.2 and earlier, when a listed code had no order or voucher.
- Fixed the “New voucher” menu, and the menu beside “Save” on the voucher and voucher code edit pages, not being reachable with the keyboard.
- Fixed the site menu on the voucher edit page linking outside the control panel when `omitScriptNameInUrls` and `usePathInfo` are both off.
- Fixed buttons and messages added by Gift Voucher's control panel JavaScript always being in English, even when a site has translations for them.
- Fixed PHP 8.4 deprecation notices.

### Deprecated
- Deprecated `Reservations::handleAfterCompletePayment()`, which no longer does anything. Declined off-site payments are now handled by `Reservations::handleAfterSaveTransaction()`.

## 4.2.0 - 2026-12-19

### Added
- Added a warning to **Manage gift vouchers** on the order page when session-based code storage is in use, as staff can't see or keep the codes a customer added in their own browser ([#28](https://github.com/verbb/gift-voucher/issues/28)).

### Changed
- Now requires Craft `5.2.0+`.
- Now requires Craft Commerce `5.1.0+`. Gift Voucher has relied on line item features added in Commerce 5.1 since 4.0.4, so on Commerce 5.0 adding items to the cart, checking out and downloading voucher PDFs failed.
- Commerce's order page, **Expanded** order exports and **Manage gift vouchers** now show only the last four characters of a voucher code to staff without the **Manage codes** permission. Codes shorter than eight characters are hidden completely. Customers, site templates, emails and PDFs still get the full code.
- Improved the performance of the voucher code edit screen for codes with many redemptions.

### Fixed
- Fixed a moderate-severity information disclosure vulnerability.
- Fixed voucher codes being added to the cart without a discount when their voucher had been deleted. Those codes are now refused.
- Fixed voucher codes disappearing from the control panel when their voucher was permanently deleted.
- Fixed voucher codes only being accepted in their exact letter case on PostgreSQL. A code entered in another case is now accepted, as it already was on MySQL, unless it matches more than one code.
- Fixed the Vouchers index status menu and voucher status conditions not offering the Live, Pending and Expired statuses. Enabled is still offered, so existing status conditions keep working.
- Fixed the `after` and `before` voucher and code query params returning everything when used together. They now return only the vouchers or codes between the two dates, as documented.
- Fixed the Klaviyo Connect integration never sending a voucher's slug and URL. They're now added to the line item properties Klaviyo Connect sends, without replacing any it sets itself.
- Fixed voucher code custom field values not being migrated when upgrading to Craft 5. Sites that have already upgraded have their code values restored from the old content table for codes that haven't been given new field values since.
- Fixed payments failing for the outstanding balance of an order completed before updating to Gift Voucher 4.0.20, or placing a hold on its voucher code that Retry could then redeem a second time.
- Fixed gift voucher codes being debited for included tax that Commerce removes (for addresses outside the tax zone or with a valid VAT ID) when vouchers apply before tax, which could also leave the order total below zero.
- Fixed customers paying the wrong amount for a custom amount voucher that also has its own price, when a Commerce sale applied.
- Fixed voucher codes not being generated or redeemed when a completed order contained a custom line item. ([#136](https://github.com/verbb/gift-voucher/issues/136))
- Fixed voucher codes not being generated when the “Voucher Code Characters” setting contained accented or other non-ASCII characters, or was blank.
- Fixed saving the Emails settings deleting the voucher code field layout, which made every code's custom field values unavailable.
- Fixed customers being unable to pay for an order with a gift voucher when a payment was declined after an earlier off-site payment attempt.
- Fixed order emails being sent by a queue worker before all of the order's voucher codes had been created.
- Fixed voucher types saved or deleted in a request (such as in a migration) not being reflected in voucher type lookups for the rest of that request, which caused errors when saving vouchers of a newly created type.
- Fixed voucher codes not being applied when added before the cart was saved, or by a visitor without a session yet, such as when following an auto-redeem voucher link.
- Fixed gift vouchers still applying alongside a Commerce discount set to stop processing when its coupon code was entered in a different letter case.
- Fixed slow cart updates and high memory use for carts with a voucher code when a discount that stops subsequent discounts has many coupons.
- Fixed recalculating a completed order in the control panel removing the voucher that was redeemed on it.
- Fixed `craft.giftVoucher.isVoucher()` and `craft.giftVoucher.getPdfUrl()` throwing an error for orders containing a Commerce custom line item.
- Fixed the Klaviyo Connect integration throwing an error for orders containing a Commerce custom line item.
- Fixed code queries filtered by `voucher` returning every code when no voucher matched the SKU, or when the voucher wasn't saved yet.
- Fixed an error on the Vouchers index when showing the Price column.
- Fixed values for code fields that use a “Gift Voucher” condition not being saved, as the condition never matched the code's voucher.
- Fixed the “Voucher Code Character Length” setting accepting a blank, zero or negative value, which caused voucher code generation to hang.
- Fixed changing a voucher code's voucher in the control panel not being saved.
- Fixed voucher code amounts in the control panel saving the wrong value when left blank, entered with a thousands separator, or entered in a comma-decimal locale. Amounts are now read in the user's number format and must be 0 or more.
- Fixed completed orders containing vouchers failing to save after a required field was added to the voucher code field layout.
- Fixed an error when adding a site, or applying project config, with a voucher type last saved before Gift Voucher 4.0.11.
- Fixed Settings › Emails only listing the primary store's emails, removing other stores' settings when saved, and linking to a page that doesn't exist.
- Fixed the “Manage gift vouchers” modal when editing an order in the control panel not showing an error for an invalid, expired or used-up voucher code.
- Fixed the Vouchers index and voucher edit page offering voucher types on sites they aren't enabled for, which caused an error when saving a new voucher or switching site. ([#153](https://github.com/verbb/gift-voucher/issues/153))
- Fixed the Duplicate action being available on the Voucher Codes index, where it always failed.
- Fixed the Voucher Codes index running extra order queries for every row in the Order column.
- Fixed the “Manage gift vouchers” order action not appearing in the control panel when Craft is configured without a `cpTrigger`.
- Fixed the `afterSaveVoucherType` event's `isNew` property always being `false`.
- Fixed voucher codes with a leading or trailing space, such as when pasted from a voucher email, being rejected as not valid.

## 4.1.2 - 2026-12-05

### Fixed
- Fixed vouchers failing to save on multi-site installs when their voucher type wasn't enabled for every site. Vouchers now only propagate to the sites their voucher type is enabled for. ([#153](https://github.com/verbb/gift-voucher/issues/153))

## 4.1.1 - 2026-11-30

### Fixed
- Fixed a high-severity price manipulation vulnerability. ([GHSA-4954-mjg4-gx8m](https://github.com/verbb/gift-voucher/security/advisories/GHSA-4954-mjg4-gx8m))

## 4.1.0 - 2026-11-24

### Added
- Added a setup checklist to the Vouchers landing page on new installs, which walks through creating a voucher type, a voucher and the first code, ticking each step off from your data. The usual Vouchers index returns once the first voucher is created, and sites that update the plugin keep their Vouchers index.

### Changed
- Settings › Emails now shows a “No Commerce emails yet” empty state when there isn't a Commerce email yet, explaining how to add one, with a button to create it.

### Fixed
- Fixed Settings › Emails showing an empty table instead of its empty message when Commerce had no emails.

### Removed
- Removed the welcome page shown after installing the plugin, along with its install tracking. New installs now go to the Vouchers index.

## 4.0.27 - 2026-11-01

### Fixed
- Fixed uninstalling the plugin not removing its project config, and reinstalling not detecting existing project config.
- Fixed an error when sending a second Commerce email with an attached voucher PDF in the same request or queue run.
- Fixed a template set by the `beforeRenderPdf` event not being used to render the voucher PDF.
- Fixed cancelling the `beforeMatchCode` event not rejecting the voucher code.
- Fixed `Voucher::getIsEditable()` and voucher type index sources reporting vouchers as not editable for non-admin users with permission to manage that voucher type.
- Fixed Gift Voucher permissions not being registered on Craft Team and Enterprise editions.
- Fixed a database error when filtering voucher codes by the Disabled status.
- Fixed `Code::getPdfUrl()` ignoring its `option` argument.

## 4.0.26 - 2026-10-22

### Changed
- Updated the frontend build toolchain to Vite 8.3.4.

## 4.0.25 - 2026-10-17

### Fixed
- Fixed checkout failing when an applied gift voucher had no remaining order value to cover.

## 4.0.24 - 2026-10-15

### Added
- Added the `maxVoucherCodesPerOrder` setting, defaulting to 500. Orders exceeding this combined voucher quantity must be reduced before starting checkout, or the limit increased in configuration. Payments already in progress retain full fulfilment.

### Changed
- Limited voucher and coupon submissions through Gift Voucher to approximately one request per second per IP address. Faster submissions return HTTP 429; integrations should wait before retrying.
- Updated Craft API usage to avoid deprecated calls.
- Changed the default and fallback voucher PDF filename to `Gift-Voucher.pdf`. Custom filename formats are unchanged.

### Fixed
- Fixed a medium-severity denial-of-service vulnerability.
- Fixed a medium-severity authorization vulnerability.
- Fixed a medium-severity information disclosure vulnerability.
- Fixed two low-severity authorization vulnerabilities.
- Fixed a low-severity rate-limit bypass vulnerability.
- Fixed payment retries being blocked after a gateway created an incomplete payment attempt. ([#151](https://github.com/verbb/gift-voucher/issues/151))

## 4.0.23 - 2026-10-07

### Changed
- Require Verbb Base 3.0.20 or later so shared control-panel layouts use the current asset bundle namespace. ([verbb-base#3](https://github.com/verbb/verbb-base/issues/3))

## 4.0.22 - 2026-10-05

### Fixed
- Fixed a medium-severity denial-of-service vulnerability.
- Fixed a low-severity authorization vulnerability.
- Fixed a low-severity denial-of-service vulnerability affecting bulk code generation.
- Fixed a low-severity authorization vulnerability affecting multisite voucher previews.
- Fixed a low-severity information disclosure vulnerability affecting PDF error logging.

## 4.0.21 - 2026-10-02

### Changed
- Updated the required version of `verbb/base` to 3.0.19.

### Fixed
- Fixed a high-severity server-side template injection vulnerability.
- Fixed a high-severity information disclosure vulnerability.
- Fixed a high-severity stored-value authorization vulnerability affecting order-based code storage.
- Fixed a low-severity authorization vulnerability affecting site-specific voucher content.
- Fixed a low-severity information disclosure vulnerability affecting scheduled and expired vouchers.

## 4.0.20 - 2026-09-30 [CRITICAL]

### Changed
- Route plugin settings through the plugin’s authorized settings controller.

### Fixed
- Fixed a high-severity stored-value accounting vulnerability.
- Fixed a critical-severity authorization vulnerability affecting Commerce orders. ([GHSA-7p57-rcrw-9rqm](https://github.com/verbb/gift-voucher/security/advisories/GHSA-7p57-rcrw-9rqm))
- Fixed an information disclosure vulnerability affecting voucher code access.
- Fixed an XSS vulnerability.

## 4.0.19 - 2026-09-23

### Changed
- Render voucher SKU and description formats in Twig sandbox.

### Fixed
- Fix saving one settings page resetting settings on the other pages.

## 4.0.18 - 2026-09-14

### Changed
- Align documentation filenames with page titles and update internal links.
- Updated documentation for clearer, more consistent guidance.

## 4.0.17 - 2026-09-13

### Changed
- Normalize plugin settings.

## 4.0.16 - 2026-08-20

### Added
- Add support for `dompdf/dompdf` v3.

## 4.0.15 - 2026-06-27

### Added
- Add `dompdf/dompdf:^3.0` support for PHP 8.5 compatibility.

## 4.0.14 - 2026-06-20

### Fixed
- Fix isVoucherAdjustment to check adjustment type and add getVoucherCodeKey Twig helper.

## 4.0.13 - 2026-04-29

### Changed
- Only test line items which are not custom line items when searching for a Voucher purchasable.

## 4.0.12 - 2026-01-13

### Changed
- Update voucher handling for `includeShipping = false` to include non-inclusive tax.

### Fixed
- Fix an error when saving voucher types.

## 4.0.11 - 2025-11-29

### Added
- Add support for sorting Voucher Codes by “Original Amount”, “Current Amount”, “Expiry Date”, and “Date Updated”.
- Add Description Format to Voucher Types to allow control over the line item description for a Voucher.

## 4.0.10 - 2025-11-06

### Fixed
- Fix PDF handling for Craft Cloud.

## 4.0.9 - 2025-07-18

### Added
- Add `includeShipping` plugin setting to include or exclude shipping costs for voucher redemption.
- Add multisite menu to bulk-generate form also.
- Add Voucher as CodeQuery Condition.
- Add `afterBulkGenerateCodesEvent` event.

### Changed
- Update English translations.
- Exclude shipping adjustments on line items when `includeShipping` is false.
- Update voucher shipping handling to support line item shipping rates.

### Fixed
- Fix an error when downloading PDF vouchers.
- Fix an error for shipping/tax categories.

## 4.0.8 - 2025-07-18

### Added
- Add `includeShipping` plugin setting to include or exclude shipping costs for voucher redemption.

### Changed
- Update English translations.
- Update voucher shipping handling to support line item shipping rates.

### Fixed
- Fix an error when downloading PDF vouchers.
- Fix an error for shipping/tax categories.

## 4.0.7 - 2025-05-02

### Fixed
- Fix an error when generating PDFs for vouchers with no orders.

## 4.0.6 - 2025-05-01

### Changed
- Update PDF URLs to use UIDs instead of IDs.

### Fixed
- Fix PDF handling for Craft Cloud.

## 4.0.5 - 2025-03-05

### Changed
- Improve redemption querying performance.

### Fixed
- Fix `deleteRedemption` return value.

## 4.0.4 - 2024-10-20

### Fixed
- Fix an error when creating custom line items.

## 4.0.3 - 2024-09-07

### Changed
- Change “Share” button to “View” for vouchers, for consistency with Craft/Commerce.

### Fixed
- Fix missing `product` variable when previewing a voucher.
- Fix an error when duplicating a voucher.
- Fix saving a code with a decimal value being cast to an int.

## 4.0.2 - 2024-07-21

### Fixed
- Fix an error when adding a custom-priced voucher to the cart.

## 4.0.1 - 2024-07-10

### Added
- Add support for `orderSite` for PDF URLs.

### Changed
- Update English translations.
- Switch session handler to use Craft’s Session helper.

### Fixed
- Fix an error when saving a new site.
- Fix session-handling to check for console requests.
- Fix vouchers always being re-saved when updating a site or force-applying project config.

## 4.0.0 - 2024-05-27

### Changed
- Now requires PHP `8.2.0+`.
- Now requires Craft `5.0.0+`.
- Now requires Craft Commerce `5.0.0+`.

## 3.0.22 - 2026-08-20

### Added
- Add support for `dompdf/dompdf` v3.

## 3.0.21 - 2026-01-13

### Changed
- Update voucher handling for `includeShipping = false` to include non-inclusive tax.

## 3.0.20 - 2025-11-29

### Added
- Add support for sorting Voucher Codes by “Original Amount”, “Current Amount”, “Expiry Date”, and “Date Updated”.
- Add Description Format to Voucher Types to allow control over the line item description for a Voucher.

## 3.0.19 - 2025-11-06

### Fixed
- Fix PDF handling for Craft Cloud.

## 3.0.18 - 2025-07-18

### Added
- Add `includeShipping` plugin setting to include or exclude shipping costs for voucher redemption.

### Changed
- Update English translations.
- Update voucher shipping handling to support line item shipping rates.

## 3.0.17 - 2025-05-02

### Fixed
- Fix an error when generating PDFs for vouchers with no orders.

## 3.0.16 - 2025-05-01

### Changed
- Update PDF URLs to use UIDs instead of IDs.

### Fixed
- Fix PDF handling for Craft Cloud.

## 3.0.15 - 2025-03-05

### Changed
- Improve redemption querying performance.

### Fixed
- Fix `deleteRedemption` return value.

## 3.0.14 - 2024-09-07

### Changed
- Change “Share” button to “View” for vouchers, for consistency with Craft/Commerce.

### Fixed
- Fix missing `product` variable when previewing a voucher.
- Fix an error when duplicating a voucher.
- Fix saving a code with a decimal value being cast to an int.

## 3.0.13 - 2024-07-10

### Added
- Add support for `orderSite` for PDF URLs.

### Changed
- Update English translations.
- Switch session handler to use Craft’s Session helper.

### Fixed
- Fix an error when saving a new site.
- Fix session-handling to check for console requests.
- Fix vouchers always being re-saved when updating a site or force-applying project config.

## 3.0.12 - 2024-03-04

### Added
- Add support for programatically setting a code’s `codeKey`.

### Fixed
- Fix order of operations when uninstalling the plugin.

## 3.0.11 - 2024-01-30

### Added
- PDFs now support using the current site’s locale language and formatting.

## 3.0.10 - 2023-12-08

### Added
- Add currently-applied voucher codes to manage for modal when editing an order in the control panel.
- Add `codeKey` as an available variable for the `voucherCodesPdfFilenameFormat` setting.

### Changed
- Voucher modal now shows message instead of refreshing, ensuring unsaved changes to the order aren’t discarded.

### Fixed
- Fix “enter” key not submitting the gift voucher modal when editing an order in the control panel.
- Fix `codeKey` reference when rendering PDFs.

## 3.0.9 - 2023-10-25

### Fixed
- Implement `Element::trackChanges()` for Blitz compatibility.

## 3.0.8 - 2023-10-08

### Fixed
- Fix an issue when creating new sites and not propagating voucher types correctly.

## 3.0.7 - 2023-03-09

### Changed
- Only admins are now allowed to access plugin settings.

### Fixed
- Fix an error when creating a voucher of custom value with no value provided.
- Fix an error when creating a voucher code. (thanks @darinlarimore).

## 3.0.6 - 2022-12-25

### Fixed
- Fix an error when viewing a voucher code with no order associated with it.

## 3.0.5 - 2022-11-30

### Fixed
- Fix permissions check for managing Vouchers and Codes.
- Fix voucher and code element indexes not providing edit links due to Craft 4.3.2 changes.
- Fix cannot assign Dompdf\Options to property PdfRenderOptionsEvent::$options. (thanks @CMeldgaard).
- Fix an error when saving vouchers containing commas in price.

## 3.0.4 - 2022-11-15

### Fixed
- Fix an error when trying to generate a PDF for a voucher in the control panel.
- Fix issues with int type check, and error checking in tabs. (thanks @darinlarimore).

## 3.0.3 - 2022-11-10

### Fixed
- Fix an error when trying to edit a Code object in the control panel.

## 3.0.2 - 2022-10-23

### Added
- Add tabs for codes not working correctly in the control panel.

## 3.0.1 - 2022-10-21

### Fixed
- Fix an error when combining a Commerce discount and Gift Voucher code with `stopProcessing` enabled.
- Fix an error when saving a voucher without an SKU.
- Fix an error when applying a Craft discount code.
- Fix `codeStorage` type.
- Fix an error running `resave` console commands.

## 3.0.0 - 2022-08-25

### Added
- Add missing English translations.
- Add `dateCreated`, `dateUpdated` and `uid` to Redemption model.

### Changed
- Now requires PHP `^8.0.2`.
- Now requires Craft `^4.0.0`.
- Now requires Craft Commerce `^4.0.0`.
- Replace deprecated `Craft.postActionRequest()` for JS.

### Fixed
- Fix an error when uninstalling.
- Fix redemptions table showing the order date instead of the date of the redemption date.
- Fix an error when viewing a redemption without and order in the control panel.
- Fix an error fetching new redemption records.
- Fix a type error with redemption codes.

## 2.7.6 - 2024-03-08

### Added
- Add support for programatically setting a code’s `codeKey`.

### Fixed
- Fix order of operations when uninstalling the plugin.

## 2.7.5 - 2023-12-08

### Added
- Add currently-applied voucher codes to manage for modal when editing an order in the control panel.

### Changed
- Voucher modal now shows message instead of refreshing, ensuring unsaved changes to the order aren’t discarded.

### Fixed
- Fix “enter” key not submitting the gift voucher modal when editing an order in the control panel.

## 2.7.4 - 2023-10-08

### Fixed
- Fix an issue when creating new sites and not propagating voucher types correctly.

## 2.7.3 - 2022-10-23

### Added
- Add tabs for codes not working correctly in the control panel.

## 2.7.2 - 2022-08-25

### Added
- Add `dateCreated`, `dateUpdated` and `uid` to Redemption model.

### Fixed
- Fix redemptions table showing the order date instead of the date of the redemption date.
- Fix an error when viewing a redemption without and order in the control panel.

## 2.7.1 - 2022-06-10

### Fixed
- Fix an error when trying to redeem a voucher code, when the linked voucher has been deleted.
- Fix being unable to modify a code’s voucher in the control panel.
- Fix Swiftmailer dropping message after attaching voucher PDF.
- Fix an error in Postgres when resaving a voucher code.
- Fix PDF generation URLs not being correct in headless environments.

## 2.7.0 - 2021-12-12

### Added
- Added `resave/gift-voucher-codes` and `resave/gift-voucher-vouchers` console commands.
- Added `orderReference` to the searchable attributes for voucher codes.

### Changed
- Reverted adjuster behaviour back to 2.5.x version, fixing many issues.
- Voucher adjusters not use a `voucher` type instead of `discount` to fix many issues.

### Fixed
- Fix an error when clicking "New voucher" when adding a voucher in the Bulk Generate Codes function.
- Fix a hard-error shown when saving a voucher with no price.
- Fix "Voucher Type" column not displaying correctly for the codes element index.
- Fix "All voucher types" not appearing in the control panel for codes element index.

## 2.6.3 - 2021-10-30

### Changed
- Extend voucher expiry from 24 to 36 months.

## 2.6.2 - 2021-10-06

### Fixed
- Fix when attaching the PDF to an email, clears the body content of the email.
- Fix an override warning message not showing for the `attachPdfToEmails` config setting in the control panel.
- Fix debug console output in the control panel.

## 2.6.1 - 2021-08-23

### Fixed
- Fix shipping discount being applied when total amount already redeemed (introduced in 2.6.0).

## 2.6.0 - 2021-08-22

### Changed
- Major refactor of discount adjuster, which is used when applying a voucher code on an order. This change fixes a few issues with Commerce 3.4+.
- Discounts are now spread over all line items, when applying a voucher code. This is inline with Craft Commerce's discount adjusters are handled.
- Now requires Craft Commerce 3.4+.

### Fixed
- Fixed duplicate discounts being applied to orders when redeeming a code, in some instances.
- Fixed some cases when tax on a shipping method was being charged, despite the discount being applied to a shipping methods' cost.

## 2.5.10 - 2021-07-08

### Added
- Add `EVENT_BEFORE_MATCH_CODE` event for adding custom code matching logic. (thanks @superbigco).

### Fixed
- Fix an error when generating PDFs and custom fonts, where the temporary folder isn’t writable (or created).
- Ensure we register the discount adjuster via `EVENT_REGISTER_DISCOUNT_ADJUSTERS` to fix some compatibility issues.
- Fix vouchers being applied to new orders, when creating new orders in the control panel.

## 2.5.9 - 2021-03-29

### Added
- Add bulk voucher code generation page. (thanks @jerome2710).
- Add `EVENT_MODIFY_RENDER_OPTIONS` event for modifying the DomPDF options during render.

### Fixed
- Fix incorrectly using `fieldLayoutId` for plugin settings, when fetching Codes’ field layouts. This could lead to some installs not generating voucher codes correctly upon checkout.

## 2.5.8 - 2021-02-13

### Added
- Add `promotable` and `availableForPurchase` options to vouchers.

## 2.5.7 - 2021-01-22

### Fixed
- Fix gift vouchers attaching to emails, even when disabled.
- Change logging from `error` to `info` when an order doesn’t contain a gift voucher.

## 2.5.6 - 2020-12-12

### Added
- Add more logging around post-checkout functionality.

### Changed
- Post-checkout functionality is now performed on `EVENT_AFTER_COMPLETE_ORDER` rather than `EVENT_BEFORE_COMPLETE_ORDER`.

### Fixed
- Fix permission translation error.

## 2.5.5 - 2020-11-26

### Fixed
- Ensure critical errors are logged during the order complete event.
- Fix critical errors preventing orders from completing correctly.

## 2.5.4 - 2020-11-07

### Fixed
- Fix potential error with `isVoucher` and line item purchasables.

## 2.5.3 - 2020-11-06

### Added
- Add support to apply gift voucher from the control panel, when editing an incomplete order.
- Add ability to attach gift voucher PDFs to Commerce emails.

### Fixed
- Fix an error when no code is found when applying voucher codes.

## 2.5.2 - 2020-10-08

### Changed
- Custom fields are no longer serialized in the snapshot of a voucher. Please use `EVENT_AFTER_CAPTURE_VOUCHER_SNAPSHOT` and `EVENT_BEFORE_CAPTURE_VOUCHER_SNAPSHOT` events to opt-in any custom fields you want serialized in the snapshot. This follows Commerce's behaviour.

### Fixed
- Fix incorrectly serializing Super Table queries when taking a snapshot of Gift Vouchers when adding to the cart.
- Fix `EVENT_AFTER_CAPTURE_VOUCHER_SNAPSHOT` event not actually doing much.
- Prevent code field layout ID from being creating multiple times when saving plugin settings.

## 2.5.1 - 2020-09-18 [CRITICAL]

### Fixed
- Fix a potential security vulnerability where the last-created voucher could be redeemed by any user.
- Replace hard coded currency with order currency. (thanks @yingban).

## 2.5.0 - 2020-08-31

### Added
- Add support for Craft 3.5 field designer for code elements.
- Add support for Craft 3.5 field designer for voucher elements.

### Changed
- Now requires Craft 3.5+.
- Now requires Craft Commerce 3.2+.

## 2.4.3 - 2020-08-20

### Fixed
- Fix `getEditableVoucherTypeIds` not returning correctly.

## 2.4.2.1 - 2020-07-30

### Fixed
- Fix ErrorException from undefined variable uid. (thanks @jmauzyk).

## 2.4.2 - 2020-07-29

### Fixed
- Fix voucher site dropdown not working for multi-sites.
- Fix share and preview button alignment for vouchers.
- Fix live preview not working for vouchers.
- Fix save-as-new-voucher not working correctly.
- Fix voucher permissions to use UID instead of ID.

## 2.4.1 - 2020-06-22

### Fixed
- Add migration for potentially missing code field layout.
- Fix usage of deprecated `saleAmount`.
- Return cart errors for ajax-applying of voucher codes.

## 2.4.0 - 2020-06-18

> {warning} Please note a breaking change in removing `fieldsPath`. If you use this setting to add custom field content to your voucher codes when adding to the cart, you will need to change this. Please see the docs - https://verbb.io/craft-plugins/gift-voucher/docs/template-guides/single-voucher#line-item-options

### Changed
- Removed `fieldsPath` config setting. If you are using this setting for adding custom field content to your voucher codes, please update your templates. Use `input type="text" name="options[fieldHandle]"` instead of `input type="text" name="options[<fieldsPath>][fieldHandle]"`.

## 2.3.1 - 2020-06-15

### Fixed
- Fix potential error when trying to save a voucher code without an amount.
- Fix incorrect handling for code field layout.

## 2.3.0 - 2020-05-10

### Added
- Add project config support for voucher types.

### Fixed
- Check to ensure Klaviyo Connect plugin is installed before doing any more checks. (thanks @brianjhanson)

## 2.2.4 - 2020-04-16

### Fixed
- Fix logging error `Call to undefined method setFileLogging()`.

## 2.2.3 - 2020-04-15

### Changed
- File logging now checks if the overall Craft app uses file logging.
- Log files now only include `GET` and `POST` additional variables.

### Fixed 
- Only allow editing of voucher types if editable.

## 2.2.2 - 2020-03-16

### Fixed
- Fix order and voucher columns showing incorrect values in the voucher codes element index.
- Add “Original Amount” to voucher codes element index.
- Fix currency symbol in voucher codes element index in some cases.

## 2.2.1 - 2020-02-13

### Fixed
- Fix missing order properties for PDFs generated in CP. (thanks @jmauzyk).
- Fix `populateLineItem` to work with Commerce 3.x.

## 2.2.0 - 2020-01-29

### Added
- Craft 3.4 compatibility.
- Commerce 3.0 compatibility.

## 2.1.2 - 2020-01-09

### Fixed
- Fix `registerAdjuster` = `afterTax` not working correctly.

## 2.1.1 - 2020-01-09

### Added
- Add `registerAdjuster` plugin setting to control when the adjuster should be applied. Valid options are `beforeTax` (default) and `afterTax`.

## 2.1.0 - 2020-01-04

### Added
- Add the ability to set field layouts for Voucher Codes. (thanks @Anubarak).
- Add a field layout designer to the settings for Voucher Codes. (thanks @Anubarak).
- Add an event `PopulateCodeFromLineItemEvent` to set additional fields/properties when a new Code is created based on a Voucher/LineItem. (thanks @Anubarak).
- Add an event to validate LineItem options for custom fields in the Code. (thanks @Anubarak).
- Add a migration to include an initial empty `content` record for all existing Voucher Codes. (thanks @Anubarak).
- Add a new setting `fieldsPath` that represents the path of custom fields in the LineItems options. (thanks @Anubarak).
- Add additional Tabs for custom fields in the Voucher Code if there are any. (thanks @Anubarak).
- Add a component `codeStorage` for storing and receiving codes that are used. (thanks @Anubarak).
- Add an interface for `codeStorage` and the possibility to use custom classes/components. (thanks @Anubarak).
- Add a class `Session` for storing the used codes for an order in the session. (thanks @Anubarak).
- Add a class `Order` for storing the used codes for an order in the field layout in a Codes field. (thanks @Anubarak).
- Add a new Code relation field type. (thanks @Anubarak).
- Add template hook `cp.gift-voucher.voucher.edit.details` (thanks @samuelbirch).

### Changed
- All codeKeys are now grabbed via `GiftVoucher::getInstance()->getCodeStorage()->getCodeKeys($order);`. (thanks @Anubarak).
- All codeKeys are now set via `GiftVoucher::getInstance()->getCodeStorage()->set($codeKeys, $order);` or the `add` or `remove` function.
- This will make sure you can add a VoucherCode in the CP. (thanks @Anubarak).
- Use a custom controller to store the plugins settings ensuring the new Field Layout setting is stored properly. (thanks @Anubarak).

### Fixed
- Fixed minor session issue. (thanks @Anubarak).
- Display inactive Vouchers in the CP. (thanks @Anubarak).
- Fixed a Bug that could occur when re-saving an order via job, Craft already closes the session before running the job -> the adjuster has no valid session. (thanks @Anubarak).
- Fix missing date columns in code element index.
- Fix voucher discount being applied after tax.
- Fix incorrect multi-site URL redirection when switching sites for a voucher.

## 2.0.13 - 2019-08-25

### Fixed
- Fix incorrect migration.

## 2.0.12.1 - 2019-08-25

### Fixed
- Fix namespacing issue.

## 2.0.12 - 2019-08-25

### Added 
- Add support for Klaviyo Connect plugin.
- Add support for Commerce 3.

### Changed
- Adjust template functions `vouchers()` and `codes()` to allow criteria as params.

### Fixed
- Incorrect permission for voucher types.
- Fix anonymous requests to gift voucher previewing.
- Fix missing Commerce requirement.
- Fix missing expiryDate column.
- Fix voucher search indexes.
- Fix lack of registering Code as an element type.
- Add codeKey to searchable attributes.
- Fix legacy codes (from Craft 2) not correctly being elements.
- Fix lack of integrity constraint on codes.

## 2.0.11 - 2019-06-01

### Added
- Add override notice for settings fields.

### Fixed
- Fix missing `sku` and `price` query params.
- Fix error in element HUD.

## 2.0.10 - 2019-02-27

### Fixed
- Fix multiple tabs for voucher types not showing.
- Fix “New voucher” layout issue when switching voucher types

## 2.0.9 - 2019-02-19

### Added
- Added “Don’t allow voucher codes to be used if discounts are applied on the order”. By default, discount codes and voucher codes can be applied to an order together, which may not always be desired. This setting honours the "Don’t apply subsequent discounts if this discount is applied" for discounts.

## 2.0.8 - 2019-02-17

### Fixed
- Fix migration issue from Craft 2 to Craft 3.

## 2.0.7 - 2018-12-26

### Fixed
- Include translation of Adjuster description. Thanks (@Anubarak).
- Set the `codeKey` to the element after storing the record to use it directly after the Code is created. Thanks (@Anubarak).
- Add PDF config settings, rather than from Commerce.
- Fix PDF paper orientation and size not changing from defaults.
- Bring back missing `format` and `attach` params for PDF.

## 2.0.6 - 2018-12-14

### Changed
- Use `beforeCompleteOrder` as the event to generate codes, ensuring they can be used in emails.

## 2.0.5 - 2018-12-14

### Added
- Add `afterVoucherAdjustmentsCreated`.

### Fixed
- Fix querying codes by voucherId not working.
- Fix codes not being generated correctly after checkout completion.
- Fix redemptions not being generated correctly after checkout completion.

## 2.0.4 - 2018-12-01

### Added
- Add `beforeCaptureVoucherSnapshot` and `afterCaptureVoucherSnapshot`.

### Fixed
- Fix permissions for vouchers and codes.
- Fix error occuring when installing plugin via command line

## 2.0.3 - 2018-11-10

### Added
- Allow PDFs to be generated for single voucher codes.
- Add type to snapshot data.

### Fixed
- Fix Gift Voucher element field name.
- Fix error when deleting a voucher.
- Fix querying by `voucherId` on a code.
- Fix error when querying and saving vouchers.

## 2.0.2 - 2018-10-26

### Added
- Add product method for voucher for easy commerce compatibility
- Add field data to line item snapshot

### Changed
- Codes are now generated after the order is paid, instead of when complete
- Bring back `getPdfUrl()` and `getOrderPdfUrl()`

### Fixed
- Fix welcome redirect
- Fix empty strings being able to validate vouchers (oops)

## 2.0.1 - 2018-10-18

### Fixed
- Fixed some deprecation notices
- Fix redemption error for new codes

## 2.0.0 - 2018-10-17

- Craft 3 release.

## 1.0.1 - 2017-01-17

### Added
- Redeeming multiple vouchers.
- Added possibility to return Ajax in frontend controller.

### Changed
- Redeemed code managing.
- Change DiscountAdjuster order to apply after tax discount.

### Fixed
- Adjuster showing proper discount amount.

## 1.0.0 - 2017-12-18

- Initial release.
