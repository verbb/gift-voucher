<?php
namespace verbb\giftvoucher\services;

use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\adjusters\GiftVoucherAdjuster;

use Craft;
use craft\controllers\ElementIndexesController;
use craft\events\DefineFieldsEvent;

use craft\commerce\Plugin as Commerce;
use craft\commerce\controllers\OrdersController;
use craft\commerce\elements\Order;
use craft\commerce\models\OrderAdjustment;

use yii\base\Component;
use yii\base\ModelEvent;

/**
 * Hides voucher codes on an order from staff without the Manage codes permission. Stored orders, and what customers,
 * site templates and emails get, always keep the full code.
 */
class CodeMasking extends Component
{
    // Constants
    // =========================================================================

    public const MASK = '••••';


    // Properties
    // =========================================================================

    private bool $_maskAdjustments = false;


    // Public Methods
    // =========================================================================

    public function canViewCodes(): bool
    {
        return Craft::$app->getUser()->checkPermission('giftVoucher-manageCodes');
    }

    public function maskCode(string $codeKey): string
    {
        // The last characters help staff tell codes apart, but would give away too much of a short code.
        return self::MASK . (mb_strlen($codeKey) >= 8 ? mb_substr($codeKey, -4) : '');
    }

    /**
     * Runs a callback that turns an order into an array, with its codes masked when the current user can't view them.
     */
    public function withMaskedAdjustments(callable $callback): mixed
    {
        $original = $this->_maskAdjustments;
        $this->_maskAdjustments = true;

        try {
            return $callback();
        } finally {
            $this->_maskAdjustments = $original;
        }
    }

    public function handleDefineAdjustmentFields(DefineFieldsEvent $event): void
    {
        /** @var OrderAdjustment $adjustment */
        $adjustment = $event->sender;
        $codeKey = $this->_getCodeKey($adjustment);

        if ($codeKey === null || !$this->_shouldMask()) {
            return;
        }

        $maskedCode = $this->maskCode($codeKey);

        $event->fields['description'] = static fn(OrderAdjustment $adjustment): ?string => $adjustment->description === null ? null : str_replace($codeKey, $maskedCode, $adjustment->description);
        $event->fields['sourceSnapshot'] = static function(OrderAdjustment $adjustment) use ($maskedCode): array {
            // The UID can be used to download the code's PDF, so hide it too.
            $snapshot = $adjustment->getSourceSnapshot();

            return array_merge($snapshot, array_intersect_key(['codeKey' => $maskedCode, 'uid' => null], $snapshot));
        };
    }

    /**
     * Commerce's order editor posts adjustments back as it was given them, and saves what it's sent. Put the real code
     * back first, but only when it's one this order already has.
     */
    public function handleBeforeValidateOrder(ModelEvent $event): void
    {
        if (!Craft::$app->controller instanceof OrdersController) {
            return;
        }

        /** @var Order $order */
        $order = $event->sender;

        foreach ($order->getAdjustments() ?? [] as $adjustment) {
            $maskedCode = $this->_getCodeKey($adjustment);

            if ($maskedCode === null || !str_starts_with($maskedCode, self::MASK)) {
                continue;
            }

            $source = $this->_getOrderCode($order, $adjustment, $maskedCode);

            if (!$source) {
                continue;
            }

            $adjustment->setSourceSnapshot(array_merge($adjustment->getSourceSnapshot(), $source));

            if ($adjustment->description !== null) {
                $adjustment->description = str_replace($maskedCode, $source['codeKey'], $adjustment->description);
            }
        }
    }


    // Private Methods
    // =========================================================================

    private function _shouldMask(): bool
    {
        $controller = Craft::$app->controller;
        $action = $controller?->action?->id;

        // These actions only output orders, so nothing else that reads one in the same request gets a masked code.
        $isOrderOutput = ($controller instanceof OrdersController && in_array($action, ['edit-order', 'refresh'], true))
            || ($controller instanceof ElementIndexesController && $action === 'export');

        return ($this->_maskAdjustments || $isOrderOutput) && !$this->canViewCodes();
    }

    private function _getCodeKey(OrderAdjustment $adjustment): ?string
    {
        if (($adjustment->type ?? null) !== GiftVoucherAdjuster::ADJUSTMENT_TYPE) {
            return null;
        }

        $codeKey = $adjustment->getSourceSnapshot()['codeKey'] ?? null;

        return is_string($codeKey) && $codeKey !== '' ? $codeKey : null;
    }

    /**
     * The snapshot values hidden from an adjustment, from the order's saved adjustments or the codes applied to it.
     */
    private function _getOrderCode(Order $order, OrderAdjustment $adjustment, string $maskedCode): ?array
    {
        $codeId = (int)($adjustment->getSourceSnapshot()['id'] ?? 0);
        $matches = fn(?string $codeKey, mixed $id): bool => $codeKey !== null && (int)$id === $codeId && $this->maskCode($codeKey) === $maskedCode;
        $saved = $order->id ? Commerce::getInstance()->getOrderAdjustments()->getAllOrderAdjustmentsByOrderId($order->id) : [];

        // Check the adjustment being saved first, so one that isn't recalculated keeps exactly what it had.
        usort($saved, static fn(OrderAdjustment $a, OrderAdjustment $b): int => ($b->id === $adjustment->id) <=> ($a->id === $adjustment->id));

        foreach ($saved as $savedAdjustment) {
            $snapshot = $savedAdjustment->getSourceSnapshot();

            if ($matches($this->_getCodeKey($savedAdjustment), $snapshot['id'] ?? null)) {
                return array_intersect_key($snapshot, ['codeKey' => true, 'uid' => true]);
            }
        }

        // A code applied since the order was last saved isn't in its saved adjustments yet.
        foreach (GiftVoucher::$plugin->getCodeStorage()->getCodes($order) as $code) {
            if ($matches($code->codeKey, $code->id)) {
                return ['codeKey' => $code->codeKey, 'uid' => $code->uid];
            }
        }

        // Recalculating a completed order can restore a voucher it redeemed, which only its reservations still record.
        foreach ($order->isCompleted ? GiftVoucher::$plugin->getReservations()->getOrderCodes($order) : [] as $orderCode) {
            if ($matches($orderCode['code']->codeKey, $orderCode['code']->id)) {
                return ['codeKey' => $orderCode['code']->codeKey, 'uid' => $orderCode['code']->uid];
            }
        }

        return null;
    }
}
