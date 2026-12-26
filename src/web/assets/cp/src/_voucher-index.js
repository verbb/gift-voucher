import VoucherTypeSourceIndex from './_voucher-type-source-index.js';

(function($){

if (typeof Craft.GiftVoucher === 'undefined') {
    Craft.GiftVoucher = {};
}

var elementTypeClass = 'verbb\\giftvoucher\\elements\\Voucher';

Craft.GiftVoucher.VoucherIndex = VoucherTypeSourceIndex.extend({
    editableVoucherTypes: null,
    $newVoucherBtnVoucherType: null,
    $newVoucherBtn: null,

    init: function(elementType, $container, settings) {
        this.on('selectSource', $.proxy(this, 'updateButton'));
        this.on('selectSite', $.proxy(this, 'updateButton'));
        this.base(elementType, $container, settings);
    },

    afterInit: function() {
        // Find which of the visible voucherTypes the user has permission to create new vouchers in
        this.editableVoucherTypes = [];

        // Only the plugin's own pages set this list. Commerce's order pages load this script without it, and their voucher
        // selectors work like the ones on other Craft pages, without a "New voucher" button.
        var editableVoucherTypes = Craft.GiftVoucher.editableVoucherTypes || [];

        for (var i = 0; i < editableVoucherTypes.length; i++) {
            var voucherType = editableVoucherTypes[i];

            if (this.getSourceByKey('voucherType:' + voucherType.id)) {
                this.editableVoucherTypes.push(voucherType);
            }
        }

        this.base();
    },

    getDefaultSourceKey: function() {
        // Did they request a specific voucher type in the URL?
        if (this.settings.context === 'index' && typeof defaultVoucherTypeHandle !== 'undefined') {
            for (var i = 0; i < this.$sources.length; i++) {
                var $source = $(this.$sources[i]);
                
                if ($source.data('handle') === defaultVoucherTypeHandle) {
                    return $source.data('key');
                }
            }
        }

        return this.base();
    },

    updateButton: function() {
        if (!this.$source) {
            return;
        }

        // Get the handle of the selected source
        var selectedSourceHandle = this.$source.data('handle');

        var i, href, label;

        // Update the New Voucher button
        // ---------------------------------------------------------------------

        // Remove the old button, if there is one
        if (this.$newVoucherBtnVoucherType) {
            this.$newVoucherBtnVoucherType.remove();
            this.$newVoucherBtnVoucherType = null;
        }

        // Vouchers can only be created in the sites their voucher type is enabled for, so only offer those types
        var siteId = parseInt(this.siteId, 10);
        var siteVoucherTypes = this.editableVoucherTypes.filter(function(voucherType) {
            return !siteId || !voucherType.sites || voucherType.sites.indexOf(siteId) !== -1;
        });

        if (siteVoucherTypes.length) {
            // Determine if they are viewing a voucherType that they have permission to create vouchers in
            var selectedVoucherType;

            if (selectedSourceHandle) {
                for (i = 0; i < siteVoucherTypes.length; i++) {
                    if (siteVoucherTypes[i].handle === selectedSourceHandle) {
                        selectedVoucherType = siteVoucherTypes[i];
                        break;
                    }
                }
            }

            this.$newVoucherBtnVoucherType = $('<div class="btngroup submit"/>');
            var $menuBtn;

            // If they are, show a primary "New voucher" button, and a dropdown of the other voucher types (if any).
            // Otherwise only show a menu button
            if (selectedVoucherType) {
                href = this._getVoucherTypeTriggerHref(selectedVoucherType);
                label = (this.settings.context === 'index' ? Craft.t('gift-voucher', 'New voucher') : Craft.t('gift-voucher', 'New {voucherType} voucher', { voucherType: selectedVoucherType.name }));
                this.$newVoucherBtn = $('<a class="btn submit add icon" ' + href + '>' + Craft.escapeHtml(label) + '</a>').appendTo(this.$newVoucherBtnVoucherType);

                if (this.settings.context !== 'index') {
                    this.addListener(this.$newVoucherBtn, 'click', '_updateElementsOnReturn');
                }

                if (siteVoucherTypes.length > 1) {
                    $menuBtn = $('<button/>', {
                        type: 'button',
                        class: 'btn submit menubtn',
                        'aria-label': Craft.t('gift-voucher', 'New voucher, choose a type'),
                    }).appendTo(this.$newVoucherBtnVoucherType);
                }
            } else {
                this.$newVoucherBtn = $menuBtn = $('<button/>', {
                    type: 'button',
                    class: 'btn submit add icon menubtn',
                    'aria-label': Craft.t('gift-voucher', 'New voucher, choose a type'),
                    text: Craft.t('gift-voucher', 'New voucher'),
                }).appendTo(this.$newVoucherBtnVoucherType);
            }

            if ($menuBtn) {
                var menuHtml = '<div class="menu"><ul>';

                for (var i = 0; i < siteVoucherTypes.length; i++) {
                    var voucherType = siteVoucherTypes[i];

                    if (this.settings.context === 'index' || voucherType !== selectedVoucherType) {
                        href = this._getVoucherTypeTriggerHref(voucherType);
                        label = (this.settings.context === 'index' ? voucherType.name : Craft.t('gift-voucher', 'New {voucherType} voucher', { voucherType: voucherType.name }));
                        menuHtml += '<li><a ' + href + '>' + Craft.escapeHtml(label) + '</a></li>';
                    }
                }

                menuHtml += '</ul></div>';

                $(menuHtml).appendTo(this.$newVoucherBtnVoucherType);
                var menuBtn = new Garnish.MenuBtn($menuBtn);

                if (this.settings.context !== 'index') {
                    menuBtn.on('optionSelect', $.proxy(this, '_updateElementsOnReturn'));
                }
            }

            this.addButton(this.$newVoucherBtnVoucherType);
        }

        // Update the URL if we're on the Vouchers index
        // ---------------------------------------------------------------------

        if (this.settings.context === 'index' && typeof history !== 'undefined') {
            var uri = 'gift-voucher/vouchers';

            if (selectedSourceHandle) {
                uri += '/'+selectedSourceHandle;
            }

            history.replaceState({}, '', Craft.getUrl(uri));
        }
    },

    _getVoucherTypeTriggerHref: function(voucherType) {
        var uri = 'gift-voucher/vouchers/' + voucherType.handle + '/new';

        if (this.siteId && this.siteId != Craft.primarySiteId) {
            for (var i = 0; i < Craft.sites.length; i++) {
                if (Craft.sites[i].id == this.siteId) {
                    uri += '/' + Craft.sites[i].handle;
                }
            }
        }

        // Voucher selectors are opened from a form, so keep that page open
        return 'href="' + Craft.getUrl(uri) + '"' + (this.settings.context === 'index' ? '' : ' target="_blank"');
    },

    _updateElementsOnReturn: function() {
        // The new voucher is created in another tab, so reload the list once when staff come back to this one
        this.removeListener(Garnish.$win, 'focus');
        this.addListener(Garnish.$win, 'focus', function() {
            this.removeListener(Garnish.$win, 'focus');
            this.updateElements();
        });
    }
});

// Register it!
Craft.registerElementIndexClass(elementTypeClass, Craft.GiftVoucher.VoucherIndex);

})(jQuery);
