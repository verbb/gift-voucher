<?php
namespace verbb\giftvoucher\helpers;

use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Voucher;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\NestedElementManager;
use craft\events\DuplicateNestedElementsEvent;
use craft\helpers\DateTimeHelper;
use craft\helpers\Localization;
use craft\web\Request;

use yii\base\Event;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;

class VoucherHelper
{
    // Static Methods
    // =========================================================================

    public static function voucherFromPost(?Request $request = null): Voucher
    {
        if ($request === null) {
            $request = Craft::$app->getRequest();
        }

        $voucherId = $request->getBodyParam('voucherId');
        $siteId = $request->getBodyParam('siteId');

        if ($siteId !== null) {
            $siteId = filter_var($siteId, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1],
            ]);

            if ($siteId === false) {
                throw new BadRequestHttpException('Invalid site ID.');
            }
        }

        if ($voucherId) {
            $voucher = GiftVoucher::$plugin->getVouchers()->getVoucherById($voucherId, $siteId);

            if (!$voucher) {
                throw new NotFoundHttpException(Craft::t('gift-voucher', 'No voucher with the ID “{id}”', ['id' => $voucherId]));
            }
        } else {
            $voucher = new Voucher();
            $voucher->typeId = $request->getBodyParam('typeId');
            $voucher->siteId = $siteId ?? $voucher->siteId;
        }

        if (!in_array($voucher->siteId, Craft::$app->getSites()->getEditableSiteIds(), true)) {
            throw new ForbiddenHttpException('User not permitted to edit content in this site.');
        }

        // Saving a new voucher to a site its type isn't enabled for would throw an `UnsupportedSiteException`
        $voucherType = $voucher->id ? null : $voucher->getType();

        if ($voucherType && !isset($voucherType->getSiteSettings()[$voucher->siteId])) {
            throw new BadRequestHttpException('The voucher type isn’t enabled for this site.');
        }

        return $voucher;
    }

    /**
     * Duplicates a voucher, then points the posted fields at the copy's own Matrix blocks. Craft finds posted blocks by UID, and the
     * page has the original's. Blocks it can't find are made again from the form, without their cards, addresses or other sites' content.
     */
    public static function duplicateFromPost(Voucher $voucher, Request $request): Voucher
    {
        $newIds = [];
        $collectIds = static function(DuplicateNestedElementsEvent $event) use (&$newIds): void {
            $newIds += $event->newElementIds;
        };

        // Craft triggers this for each nested field, including the ones inside other blocks and on other sites
        Event::on(NestedElementManager::class, NestedElementManager::EVENT_AFTER_DUPLICATE_NESTED_ELEMENTS, $collectIds);

        try {
            $copy = Craft::$app->getElements()->duplicateElement($voucher);
        } finally {
            Event::off(NestedElementManager::class, NestedElementManager::EVENT_AFTER_DUPLICATE_NESTED_ELEMENTS, $collectIds);
        }

        $fields = $request->getBodyParam('fields');

        if ($newIds && is_array($fields)) {
            $uids = (new Query())
                ->select(['id', 'uid'])
                ->from(Table::ELEMENTS)
                ->where(['id' => [...array_keys($newIds), ...array_values($newIds)]])
                ->pairs();
            $newUids = [];

            foreach ($newIds as $oldId => $newId) {
                // Blocks are keyed as `uid:…`, while their order is a list of UIDs
                $newUids[$uids[$oldId]] = $uids[$newId];
                $newUids["uid:$uids[$oldId]"] = "uid:$uids[$newId]";
            }

            $request->setBodyParams(['fields' => self::_replaceUids($fields, $newUids)] + $request->getBodyParams());
        }

        return $copy;
    }

    public static function populateVoucherFromPost(?Voucher $voucher = null, ?Request $request = null): Voucher
    {
        if ($request === null) {
            $request = Craft::$app->getRequest();
        }

        if ($voucher === null) {
            $voucher = static::voucherFromPost($request);
        }

        $voucher->enabled = (bool)$request->getBodyParam('enabled');

        // Without a posted price, an existing voucher keeps its own and a new one gets 0. A blank price becomes null, for the `required` rule to report.
        $postedPrice = $request->getBodyParam('price', $voucher->id ? $voucher->price : 0);
        $price = self::_normalizePrice($postedPrice);
        $voucher->price = $price === false ? null : $price;

        // Text that isn't a number can't go into `price`, so the voucher keeps it apart, to report and to show in the form again
        $voucher->setInvalidPrice($price === false ? $postedPrice : null);
        $voucher->sku = $request->getBodyParam('sku');

        $voucher->customAmount = (bool)$request->getBodyParam('customAmount');

        if ($voucher->customAmount) {
            $voucher->price = 0;
        }

        if (($postDate = $request->getBodyParam('postDate')) !== null) {
            $voucher->postDate = DateTimeHelper::toDateTime($postDate) ?: null;
        }

        if (($expiryDate = $request->getBodyParam('expiryDate')) !== null) {
            $voucher->expiryDate = DateTimeHelper::toDateTime($expiryDate) ?: null;
        }

        $voucher->promotable = (bool)$request->getBodyParam('promotable');
        $voucher->availableForPurchase = (bool)$request->getBodyParam('availableForPurchase');
        $voucher->taxCategoryId = $request->getBodyParam('taxCategoryId');
        $voucher->shippingCategoryId = $request->getBodyParam('shippingCategoryId');
        $voucher->slug = $request->getBodyParam('slug');

        $voucher->enabledForSite = (bool)$request->getBodyParam('enabledForSite', $voucher->enabledForSite);
        $voucher->title = $request->getBodyParam('title', $voucher->title);

        $voucher->setFieldValuesFromRequest('fields');

        // Last checks
        if (empty($voucher->sku)) {
            $voucher->generateSku();
        }

        return $voucher;
    }

    /**
     * Prices are entered in the user's formatting locale. Returns null for a blank price and false for input that isn't a number.
     */
    private static function _normalizePrice(mixed $value): float|false|null
    {
        if (is_string($value)) {
            $value = Localization::normalizeNumber(trim($value));
        }

        if ($value === null || $value === '') {
            return null;
        }

        return is_numeric($value) && is_finite((float)$value) ? (float)$value : false;
    }

    private static function _replaceUids(array $values, array $newUids): array
    {
        $replaced = [];

        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $value = self::_replaceUids($value, $newUids);
            } elseif (is_string($value)) {
                $value = $newUids[$value] ?? $value;
            }

            $replaced[$newUids[$key] ?? $key] = $value;
        }

        return $replaced;
    }
}
