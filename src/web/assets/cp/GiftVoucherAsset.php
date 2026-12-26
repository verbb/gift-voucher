<?php
namespace verbb\giftvoucher\web\assets\cp;

use craft\web\AssetBundle;
use craft\web\View;
use craft\web\assets\cp\CpAsset;

use verbb\base\web\assets\cp\CpAsset as VerbbCpAsset;

class GiftVoucherAsset extends AssetBundle
{
    // Public Methods
    // =========================================================================

    public function init(): void
    {
        $this->sourcePath = '@verbb/giftvoucher/web/assets/cp/dist';

        $this->depends = [
            VerbbCpAsset::class,
            CpAsset::class,
        ];

        $this->css = [
            'gift-voucher.css',
        ];

        $this->js = [
            'gift-voucher.js',
        ];

        parent::init();
    }

    public function registerAssetFiles($view): void
    {
        parent::registerAssetFiles($view);

        if (!$view instanceof View) {
            return;
        }

        // `Craft.t()` returns the English source for anything not listed here. Include the messages used by scripts in the
        // templates as well as those in `src/*.js`.
        $view->registerTranslations('gift-voucher', [
            'Add voucher code',
            'Are you sure you want to delete “{name}” and all its vouchers?',
            'Cancel',
            'Manage gift vouchers',
            'New code',
            'New voucher',
            'New voucher, choose a type',
            'New {voucherType} voucher',
            'No voucher types exist yet.',
            'Voucher code removed.',
        ]);
    }
}
