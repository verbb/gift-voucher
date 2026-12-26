<?php
namespace verbb\giftvoucher\fields;

use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\storage\Order as OrderStorage;

use Craft;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\fields\BaseRelationField;
use craft\helpers\Html;

use craft\commerce\db\Table;
use craft\commerce\elements\Order as CommerceOrder;

class Codes extends BaseRelationField
{
    // Public Methods
    // =========================================================================

    public static function displayName(): string
    {
        return Craft::t('gift-voucher', 'Gift Voucher Code');
    }

    public static function icon(): string
    {
        return '@verbb/giftvoucher/icon-mask.svg';
    }

    public static function elementType(): string
    {
        return Code::class;
    }

    public static function defaultSelectionLabel(): string
    {
        return Craft::t('gift-voucher', 'Add a gift voucher code');
    }

    public function normalizeValueFromRequest(mixed $value, ?ElementInterface $element): mixed
    {
        if ($this->_isCodeStorage($element)) {
            // Order storage is server-owned; storefront requests must not replace its persisted code relationships.
            if (!$this->_canEditStoredCodes($element)) {
                return $element->getFieldValue($this->handle);
            }

            // The order page always posts an array, even with no codes left. Leave anything else to Craft.
            if (is_array($value)) {
                $value = $this->_getEditedCodeIds($value, $element);
            }
        }

        return parent::normalizeValueFromRequest($value, $element);
    }


    // Protected Methods
    // =========================================================================

    protected function inputHtml(mixed $value, ?ElementInterface $element, bool $inline): string
    {
        $html = parent::inputHtml($value, $element, $inline);

        if (!$this->_isCodeStorage($element) || !$element->id) {
            return $html;
        }

        // Post the codes the order already has, so saving can tell what was changed in the field. Load them again, as an
        // order that failed to save is shown with its unsaved codes.
        $order = CommerceOrder::find()->id($element->id)->status(null)->one() ?? $element;

        return $html . Html::hiddenInput($this->handle . '[savedCodeIds]', implode(',', $this->_getStoredCodeIds($order)));
    }

    protected function settingsTemplateVariables(): array
    {
        // Voucher type sources used to be keyed by ID. Craft wouldn't tick one of those, and saving would then drop it.
        if (is_array($this->sources)) {
            $voucherTypes = GiftVoucher::$plugin->getVoucherTypes();
            $this->sources = array_map(fn(string $key): string => $voucherTypes->getCurrentSourceKey($key) ?? $key, $this->sources);
        }

        return parent::settingsTemplateVariables();
    }


    // Private Methods
    // =========================================================================

    private function _isCodeStorage(?ElementInterface $element): bool
    {
        $storage = GiftVoucher::$plugin->getCodeStorage();

        return $element instanceof CommerceOrder &&
            $storage instanceof OrderStorage &&
            $storage->fieldHandle === $this->handle;
    }

    private function _canEditStoredCodes(CommerceOrder $order): bool
    {
        $user = Craft::$app->getUser();

        // Staff who can edit orders and already see every code can manage a cart's codes on the order edit page.
        return Craft::$app->getRequest()->getIsCpRequest() &&
            $user->checkPermission('commerce-editOrders') &&
            $user->checkPermission('giftVoucher-manageCodes') &&
            !$this->_isSavedAsCompleted($order);
    }

    private function _isSavedAsCompleted(CommerceOrder $order): bool
    {
        // A completed order's vouchers have already been redeemed, so a code added now would never be debited, and could
        // replace one that was. Check what's saved, as Commerce can set `isCompleted` from the posted order before it
        // sets the fields, depending on its version.
        return (new Query())
            ->from(Table::ORDERS)
            ->where(['id' => $order->id, 'isCompleted' => true])
            ->exists();
    }

    private function _getEditedCodeIds(array $value, CommerceOrder $order): array
    {
        $savedCodeIds = $value['savedCodeIds'] ?? null;
        unset($value['savedCodeIds']);

        $postedIds = $this->_normalizeIds($value);

        // Without the codes the page was opened with, use exactly what was posted.
        if (!is_string($savedCodeIds)) {
            return $postedIds;
        }

        $openedIds = $this->_normalizeIds(explode(',', $savedCodeIds));
        $storedIds = $this->_getStoredCodeIds($order);

        if ($openedIds === $storedIds) {
            return $postedIds;
        }

        // The order's codes have changed since the page was opened, by the customer or in "Manage gift vouchers". Keep
        // those changes, and only add or remove the codes that were changed in the field.
        $removedIds = array_diff($openedIds, $postedIds);
        $addedIds = array_diff($postedIds, $openedIds);

        return array_values(array_unique([...array_diff($storedIds, $removedIds), ...$addedIds]));
    }

    private function _getStoredCodeIds(CommerceOrder $order): array
    {
        // Include disabled codes, as the field shows them.
        $query = clone $order->getFieldValue($this->handle);

        return $this->_normalizeIds($query->status(null)->limit(null)->ids());
    }

    private function _normalizeIds(array $ids): array
    {
        return array_values(array_filter(array_map('intval', array_filter($ids, 'is_numeric'))));
    }
}
