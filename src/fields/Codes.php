<?php
namespace verbb\giftvoucher\fields;

use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\storage\Order as OrderStorage;

use Craft;
use craft\base\ElementInterface;
use craft\fields\BaseRelationField;

use craft\commerce\elements\Order as CommerceOrder;

class Codes extends BaseRelationField
{
    // Public Methods
    // =========================================================================

    public static function displayName(): string
    {
        return Craft::t('gift-voucher', 'Gift Voucher Code');
    }

    public static function elementType(): string
    {
        return Code::class;
    }

    public static function defaultSelectionLabel(): string
    {
        return Craft::t('gift-voucher', 'Add a gift voucher code');
    }

    public function normalizeValueFromRequest(mixed $value, ?ElementInterface $element = null): mixed
    {
        $storage = GiftVoucher::$plugin->getCodeStorage();

        if (
            $element instanceof CommerceOrder &&
            $storage instanceof OrderStorage &&
            $storage->fieldHandle === $this->handle &&
            !$this->_canEditStoredCodes()
        ) {
            // Order storage is server-owned; storefront requests must not replace its persisted code relationships.
            return $element->getFieldValue($this->handle);
        }

        return parent::normalizeValueFromRequest($value, $element);
    }


    // Private Methods
    // =========================================================================

    private function _canEditStoredCodes(): bool
    {
        $user = Craft::$app->getUser();

        // Staff who can edit orders and already see every code can still manage them on the order edit screen
        return Craft::$app->getRequest()->getIsCpRequest() &&
            $user->checkPermission('commerce-editOrders') &&
            $user->checkPermission('giftVoucher-manageCodes');
    }
}
