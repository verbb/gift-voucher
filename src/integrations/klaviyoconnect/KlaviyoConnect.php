<?php
namespace verbb\giftvoucher\integrations\klaviyoconnect;

use verbb\giftvoucher\elements\Voucher;

use yii\base\Component;

use craft\commerce\enums\LineItemType;
use fostercommerce\klaviyoconnect\events\AddLineItemCustomPropertiesEvent;

class KlaviyoConnect extends Component
{
    // Public Methods
    // =========================================================================

    public function addLineItemCustomProperties(AddLineItemCustomPropertiesEvent $e): void
    {
        $eventName = $e->event;
        $order = $e->order;
        $lineItem = $e->lineItem;

        // Klaviyo Connect sends custom line items (Commerce 5.1+) too, but they have no purchasable, and Commerce
        // throws when one is requested. Checking the enum instance first keeps this safe on Commerce versions
        // without line item types.
        $type = $lineItem->type ?? null;

        if ($type instanceof LineItemType && $type === LineItemType::Custom) {
            return;
        }

        $voucher = $lineItem->getPurchasable();

        if (!$voucher instanceof Voucher) {
            return;
        }

        // Add the voucher's slug and URL to the properties Klaviyo Connect has already set, keeping any it set itself.
        $properties = is_array($e->properties) ? $e->properties : [];
        $properties['Slug'] ??= $voucher->slug;

        if ($url = $voucher->getUrl()) {
            $properties['ProductURL'] ??= $url;
        }

        $e->properties = $properties;
    }
}
