<?php
namespace verbb\giftvoucher\controllers;

use verbb\giftvoucher\GiftVoucher;

use Craft;

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;

use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;

class OrderVouchersController extends CartController
{
    // Public Methods
    // =========================================================================

    public function init(): void
    {
        $this->requirePermission('giftVoucher-manageVouchers');

        parent::init();
    }


    // Protected Methods
    // =========================================================================

    protected function resolveOrder(): Order
    {
        $orderId = filter_var($this->request->getRequiredBodyParam('orderId'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        if ($orderId === false) {
            throw new BadRequestHttpException('Invalid order ID.');
        }

        $order = Commerce::getInstance()->getOrders()->getOrderById($orderId);

        if (!$order) {
            throw new NotFoundHttpException('Order not found.');
        }

        $user = Craft::$app->getUser()->getIdentity();

        if (!$user || !GiftVoucher::$plugin->getOrderPermissions()->canManage($order, $user)) {
            throw new ForbiddenHttpException('You are not authorized to manage vouchers for this order.');
        }

        // Commerce stops recalculating a cart once it's paid, and leaves it that way if the order then fails to complete, so its
        // discount wouldn't follow the codes. The customer may have paid for its items already, so this keeps their prices.
        // Completed orders are refused above.
        if ($order->getRecalculationMode() === Order::RECALCULATION_MODE_NONE) {
            $order->setRecalculationMode(Order::RECALCULATION_MODE_ADJUSTMENTS_ONLY);
        }

        return $order;
    }

    protected function getVoucherCode(): ?string
    {
        $codeId = $this->request->getParam('codeId');

        if ($codeId === null) {
            return parent::getVoucherCode();
        }

        // Staff without Manage codes don't have the code itself, so the order's voucher list identifies it by ID.
        foreach (GiftVoucher::$plugin->getCodeStorage()->getCodes($this->_cart) as $code) {
            if (is_scalar($codeId) && (string)$code->id === (string)$codeId) {
                return $code->codeKey;
            }
        }

        $this->_cart->addErrors(['voucherCode' => Craft::t('gift-voucher', 'Voucher code is not valid')]);

        return null;
    }

    protected function cartArray(Order $cart): array
    {
        return GiftVoucher::$plugin->getCodeMasking()->withMaskedAdjustments(fn(): array => parent::cartArray($cart));
    }
}
