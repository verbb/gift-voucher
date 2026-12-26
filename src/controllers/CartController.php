<?php
namespace verbb\giftvoucher\controllers;

use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\filters\CodeRateLimiter;

use Craft;

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\commerce\controllers\BaseFrontEndController;

use yii\web\ForbiddenHttpException;
use yii\web\Response;

class CartController extends BaseFrontEndController
{
    // Properties
    // =========================================================================

    protected Order $_cart;

    private string $_cartVariable;


    // Public Methods
    // =========================================================================

    public function init(): void
    {
        parent::init();

        $this->_cartVariable = Commerce::getInstance()->getSettings()->cartVariable;
    }

    public function behaviors(): array
    {
        return array_merge(parent::behaviors(), [
            'codeRateLimiter' => [
                'class' => CodeRateLimiter::class,
                'only' => ['add-code'],
            ],
        ]);
    }

    public function actionAddCode(): ?Response
    {
        $this->requirePostRequest();

        $this->_cart = $this->resolveOrder();

        $voucherCode = $this->getVoucherCode();

        if ($voucherCode === null) {
            return $this->_returnCart();
        }

        $error = '';

        // Check to see if this is a Gift Voucher code
        GiftVoucher::$plugin->getCodes()->matchCode($voucherCode, $error, $this->_cart);

        // Codes are often pasted with surrounding whitespace. Ignore it, unless a code key has that exact value.
        $trimmedCode = trim($voucherCode);

        if ($error && $trimmedCode !== $voucherCode && !Code::find()->codeKey($voucherCode)->status(null)->exists()) {
            $voucherCode = $trimmedCode;
            $error = '';

            GiftVoucher::$plugin->getCodes()->matchCode($voucherCode, $error, $this->_cart);
        }

        if ($error) {
            // Check to see if it's a Coupon code. Without a store, Commerce uses the current site's, which in the control panel
            // is the primary site's store, whichever store the order belongs to.
            $isCouponCode = Commerce::getInstance()->getDiscounts()->getDiscountByCode($voucherCode, $this->_cart->storeId);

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

        $this->_cart = $this->resolveOrder();

        $voucherCode = $this->getVoucherCode();

        if ($voucherCode === null) {
            return $this->_returnCart();
        }

        $removed = GiftVoucher::$plugin->getCodeStorage()->remove($voucherCode, $this->_cart);

        // Match how the code was added, ignoring surrounding whitespace unless that exact value was removed.
        $trimmedCode = trim($voucherCode);

        if (!$removed && $trimmedCode !== $voucherCode) {
            GiftVoucher::$plugin->getCodeStorage()->remove($trimmedCode, $this->_cart);
        }

        return $this->_returnCart();
    }


    // Protected Methods
    // =========================================================================

    protected function resolveOrder(): Order
    {
        // The order page has its own controller for an order's vouchers. Site requests always use the current cart, ignoring
        // any `orderId` so existing templates keep working.
        if ($this->request->getParam('orderId') !== null && $this->request->getIsCpRequest()) {
            throw new ForbiddenHttpException('An order cannot be selected for this request.');
        }

        return Commerce::getInstance()->getCarts()->getCart();
    }

    protected function getVoucherCode(): ?string
    {
        $voucherCode = $this->request->getParam('voucherCode');

        // Request values always identify code keys; storage also accepts internal element IDs.
        if (is_int($voucherCode)) {
            $voucherCode = (string)$voucherCode;
        }

        if ($voucherCode === null || (is_string($voucherCode) && trim($voucherCode) === '')) {
            $this->_cart->addErrors(['voucherCode' => Craft::t('gift-voucher', 'No voucher code provided.')]);

            return null;
        }

        if (!is_string($voucherCode)) {
            $this->_cart->addErrors(['voucherCode' => Craft::t('gift-voucher', 'Voucher code is not valid')]);

            return null;
        }

        return $voucherCode;
    }


    // Private Methods
    // =========================================================================

    private function _returnCart(): ?Response
    {
        // Test if we've already set errors on the cart - below we're saving the order again, wiping out current errors
        if ($this->_cart->hasErrors()) {
            $error = Craft::t('commerce', 'Unable to update cart.');

            if ($this->request->getAcceptsJson()) {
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

            if ($this->request->getAcceptsJson()) {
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

        if ($this->request->getAcceptsJson()) {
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
