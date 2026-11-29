<?php
namespace verbb\giftvoucher\controllers;

use verbb\giftvoucher\GiftVoucher;

use Craft;

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\commerce\controllers\BaseFrontEndController;

use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class CartController extends BaseFrontEndController
{
    // Properties
    // =========================================================================

    private Order $_cart;
    private string $_cartVariable;


    // Public Methods
    // =========================================================================

    public function init(): void
    {
        parent::init();

        $this->_cartVariable = Commerce::getInstance()->getSettings()->cartVariable;

        $request = Craft::$app->getRequest();
        $orderId = $request->getParam('orderId');

        // The control panel order screen passes in the order being edited. Front-end requests always work on the current cart.
        if ($request->getIsCpRequest() && $orderId !== null && $orderId !== '') {
            $this->_cart = $this->_getCpOrder($orderId);
        } else {
            $this->_cart = Commerce::getInstance()->getCarts()->getCart();
        }
    }

    public function actionAddCode(): ?Response
    {
        $this->requirePostRequest();

        $request = Craft::$app->getRequest();

        $voucherCode = $request->getParam('voucherCode');

        if (!$voucherCode || trim($voucherCode) == '') {
            $this->_cart->addErrors(['voucherCode' => Craft::t('gift-voucher', 'No voucher code provided.')]);

            return $this->_returnCart();
        }

        $error = '';

        // Check to see if this is a Gift Voucher code
        GiftVoucher::$plugin->getCodes()->matchCode($voucherCode, $error);

        if ($error) {
            // Check to see if it's a Coupon code
            $isCouponCode = Commerce::getInstance()->getDiscounts()->getDiscountByCode($voucherCode);

            if ($isCouponCode) {
                $couponError = '';

                // Try and apply the coupon code
                $this->_cart->couponCode = $voucherCode;
                $couponCode = Commerce::getInstance()->getDiscounts()->orderCouponAvailable($this->_cart, $couponError);

                if ($couponError) {
                    $this->_cart->addErrors(['couponCode' => $couponError]);

                    return $this->_returnCart();
                }

                return $this->_returnCart();
            }

            $this->_cart->addErrors(['voucherCode' => $error]);

            return $this->_returnCart();
        }

        // Get already stored voucher codes
        // $giftVoucherCodes = $session->get('giftVoucher.giftVoucherCodes');
        GiftVoucher::$plugin->getCodeStorage()->add($voucherCode, $this->_cart);

        return $this->_returnCart();
    }

    public function actionRemoveCode(): ?Response
    {
        $this->requirePostRequest();

        $request = Craft::$app->getRequest();

        $voucherCode = $request->getParam('voucherCode');
        GiftVoucher::$plugin->getCodeStorage()->remove($voucherCode, $this->_cart);

        return $this->_returnCart();
    }


    // Private Methods
    // =========================================================================

    private function _getCpOrder(mixed $orderId): Order
    {
        $request = Craft::$app->getRequest();
        $user = Craft::$app->getUser();

        // Selecting another order is only for staff managing vouchers on an order they're allowed to edit
        if (!$request->getIsCpRequest() || !$user->checkPermission('giftVoucher-manageVouchers') || !$user->checkPermission('commerce-editOrders')) {
            throw new ForbiddenHttpException('An order cannot be selected for this request.');
        }

        $orderId = filter_var($orderId, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        if ($orderId === false) {
            throw new BadRequestHttpException('Invalid order ID.');
        }

        $order = Commerce::getInstance()->getOrders()->getOrderById($orderId);

        if (!$order) {
            throw new NotFoundHttpException('Order not found.');
        }

        // The control panel only offers voucher management for incomplete orders
        if ($order->isCompleted) {
            throw new ForbiddenHttpException('Vouchers cannot be managed for a completed order.');
        }

        return $order;
    }

    private function _returnCart(): ?Response
    {
        $request = Craft::$app->getRequest();

        // Test if we've already set errors on the cart - below we're saving the order again, wiping out current errors
        if ($this->_cart->hasErrors()) {
            $error = Craft::t('commerce', 'Unable to update cart.');

            if ($request->getAcceptsJson()) {
                return $this->asJson([
                    'error' => $error,
                    'errors' => $this->_cart->getErrors(),
                    'success' => !$this->_cart->hasErrors(),
                    $this->_cartVariable => $this->cartArray($this->_cart),
                ]);
            }

            Craft::$app->getUrlManager()->setRouteParams([
                $this->_cartVariable => $this->_cart,
            ]);

            Craft::$app->getSession()->setError($error);

            return null;
        }

        //
        // Straight from Commerce
        //
        if (!$this->_cart->validate() || !Craft::$app->getElements()->saveElement($this->_cart, false)) {
            $error = Craft::t('commerce', 'Unable to update cart.');

            if ($request->getAcceptsJson()) {
                return $this->asJson([
                    'error' => $error,
                    'errors' => $this->_cart->getErrors(),
                    'success' => !$this->_cart->hasErrors(),
                    $this->_cartVariable => $this->cartArray($this->_cart),
                ]);
            }

            Craft::$app->getUrlManager()->setRouteParams([
                $this->_cartVariable => $this->_cart,
            ]);

            Craft::$app->getSession()->setError($error);

            return null;
        }

        if ($request->getAcceptsJson()) {
            return $this->asJson([
                'success' => !$this->_cart->hasErrors(),
                $this->_cartVariable => $this->cartArray($this->_cart),
            ]);
        }

        Craft::$app->getSession()->setNotice(Craft::t('commerce', 'Cart updated.'));

        Craft::$app->getUrlManager()->setRouteParams([
            $this->_cartVariable => $this->_cart,
        ]);

        return $this->redirectToPostedUrl();
    }
}
