<?php
namespace verbb\giftvoucher\fields;

use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Voucher;

use Craft;
use craft\fields\BaseRelationField;

class Vouchers extends BaseRelationField
{
    // Public Methods
    // =========================================================================

    public static function displayName(): string
    {
        return Craft::t('gift-voucher', 'Gift Vouchers');
    }

    public static function icon(): string
    {
        return '@verbb/giftvoucher/icon-mask.svg';
    }

    public static function elementType(): string
    {
        return Voucher::class;
    }

    public static function defaultSelectionLabel(): string
    {
        return Craft::t('gift-voucher', 'Add a gift voucher');
    }


    // Protected Methods
    // =========================================================================

    protected function settingsTemplateVariables(): array
    {
        // Voucher type sources used to be keyed by ID. Craft wouldn't tick one of those, and saving would then drop it.
        if (is_array($this->sources)) {
            $voucherTypes = GiftVoucher::$plugin->getVoucherTypes();
            $this->sources = array_map(fn(string $key): string => $voucherTypes->getCurrentSourceKey($key) ?? $key, $this->sources);
        }

        return parent::settingsTemplateVariables();
    }
}
