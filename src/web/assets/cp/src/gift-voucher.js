// ==========================================================================

// Gift Voucher Plugin for Craft CMS
// Author: Verbb - https://verbb.io/

// ==========================================================================

import './_voucher-index.js';
import './_code-index.js';

if (typeof Craft.GiftVoucher === typeof undefined) {
    Craft.GiftVoucher = {};
}

(function($) {

Craft.GiftVoucher.CpAddVoucher = Garnish.Base.extend({
    orderId: null,

    init: function(orderId) {
        this.orderId = orderId;

        // Commerce can create its settings menu after this runs, and can later redraw the menu without our option. So add the
        // option as the menu opens, whenever it isn't there.
        Garnish.on(Garnish.CustomSelect, 'show', (ev) => {
            const menu = ev.target;

            if (menu.$anchor && menu.$anchor.is('#order-save .menubtn[data-icon="settings"]')) {
                this._addOption(menu);
            }
        });
    },

    _addOption: function(menu) {
        const selector = '[data-action="gift-vouchers"]';
        const $list = menu.$container.children('ul').first();

        if (!$list.length || menu.$container.find(selector).length) {
            return;
        }

        // The menu still knows about an option that was redrawn away, so put that one back instead of adding another
        let $option = menu.$options.filter(selector);

        if ($option.length) {
            $option.parent().prependTo($list);
        } else {
            $option = $('<li><a data-action="gift-vouchers">' + Craft.t('gift-voucher', 'Manage gift vouchers') + '</a></li>').prependTo($list).children();

            menu.addOptions($option);
            menu.on('optionselect', $.proxy(this, '_handleMenuBtn'));
        }

        // The menu was placed before it had this option
        menu.setPositionRelativeToAnchor();
    },

    _handleMenuBtn: function(ev) {
        var $option = $(ev.selectedOption);

        // Just action our option
        if ($option.data('action') == 'gift-vouchers') {
            new Craft.GiftVoucher.GiftVouchersModal(this.orderId);
        }
    },
});

Craft.GiftVoucher.GiftVouchersModal = Garnish.Modal.extend({
    orderId: null,
    hasFadedIn: false,

    init: function(orderId) {
        this.orderId = orderId;
        this.$form = $('<form class="modal fitted gift-voucher-modal" method="post" accept-charset="UTF-8"/>').appendTo(Garnish.$bod);
        this.$body = $('<div class="body"><div class="spinner big"></div></div>').appendTo(this.$form);

        var $footer = $('<div class="footer"/>').appendTo(this.$form);
        var $mainBtnGroup = $('<div class="buttons right"/>').appendTo($footer);
        this.$cancelBtn = $('<input type="button" class="btn cancel" value="' + Craft.t('gift-voucher', 'Cancel') + '"/>').appendTo($mainBtnGroup);
        this.$saveBtn = $('<input type="submit" class="btn submit" value="' + Craft.t('gift-voucher', 'Add voucher code') + '"/>').appendTo($mainBtnGroup);
        this.$footerSpinner = $('<div class="spinner right hidden"/>').appendTo($footer);

        Craft.initUiElements(this.$form);

        // Close through Garnish, so it also unlocks the page behind. `quickHide` skips the fade, as Garnish stops handling clicks
        // while a modal fades out, and pressing Enter in the form would then submit it to the order page.
        this.addListener(this.$cancelBtn, 'click', 'quickHide');
        this.addListener(this.$saveBtn, 'click', 'onSubmit');

        this.base(this.$form);

        var data = {
            orderId: this.getOrderId(),
        };

        Craft.sendActionRequest('POST', 'gift-voucher/vouchers/get-modal-body', { data })
            .then((response) => {
                this.$body.html(response.data.html);

                // Garnish measures the window when it finishes fading in, which can be before its contents arrive
                if (this.visible && this.hasFadedIn) {
                    this.updateSizeAndPosition();
                }
            })
            .catch(({response}) => {
                // Staff who have already closed the window don't need to hear that it failed to load.
                if (!this.visible) {
                    return;
                }

                Craft.cp.displayError(response?.data?.message);

                // Without its fields, there's nothing to do in the window.
                this.quickHide();
            });

        $(this.$form).on('click', '[data-code-id]', $.proxy(this.removeCode, this));
    },

    onFadeIn() {
        this.hasFadedIn = true;
        this.base();
    },

    onFadeOut() {
        this.$form.remove();
        this.$shade.remove();
    },

    getOrderId() {
        return this.orderId;
    },

    removeCode: function(e) {
        e.preventDefault();

        var data = {
            codeId: e.currentTarget.getAttribute('data-code-id'),
            orderId: this.getOrderId(),
        };

        this.$footerSpinner.removeClass('hidden');

        Craft.sendActionRequest('POST', 'gift-voucher/order-vouchers/remove-code', { data })
            .then((response) => {
                if (response.data.success) {
                    Craft.cp.displayNotice(Craft.t('gift-voucher', 'Voucher code removed.'));

                    this.quickHide();

                    // Commerce saves the discounts on this page as they are if it has stopped recalculating the cart, which would
                    // put the code's discount back. Any other page is left alone, so it keeps staff's unsaved changes.
                    if (window.orderEdit?.data?.order?.recalculationMode === 'none') {
                        location.reload();
                    }
                } else {
                    Craft.cp.displayError(response.data.error);
                }
            })
            .catch(({response}) => {
                Craft.cp.displayError(response?.data?.message);
            })
            .finally(() => {
                this.$footerSpinner.addClass('hidden');
            });
    },

    onSubmit: function(e) {
        e.preventDefault();

        this.$footerSpinner.removeClass('hidden');

        var data = this.$form.serialize();

        // Save everything through the normal update-cart action, just like we were doing it on the front-end
        Craft.sendActionRequest('POST', 'gift-voucher/order-vouchers/add-code', { data })
            .then((response) => {
                if (response.data.success) {
                    location.reload();

                    return;
                }

                // A rejected code still returns HTTP 200, so show its reason and keep the modal open to try again.
                const errors = response.data.errors || {};
                const message = (errors.voucherCode && errors.voucherCode[0]) || response.data.error;

                Craft.cp.displayError(message);
            })
            .catch(({response}) => {
                if (response && response.data && response.data.message) {
                    Craft.cp.displayError(response.data.message);
                } else {
                    Craft.cp.displayError();
                }
            })
            .finally(() => {
                this.$footerSpinner.addClass('hidden');
            });

    },
});

})(jQuery);
