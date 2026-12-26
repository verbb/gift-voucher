<?php
namespace verbb\giftvoucher\storage;

use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\helpers\CodeHelper;

use Craft;
use craft\base\Component;
use craft\errors\MissingComponentException;
use craft\helpers\Session as SessionHelper;

use craft\commerce\elements\Order;

class Session extends Component implements CodeStorageInterface
{
    // Constants
    // =========================================================================

    public const CODE_KEY = 'giftVoucher.giftVoucherCodes';


    // Public Methods
    // =========================================================================

    /**
     * Add a code
     *
     * @param                                $code
     *
     * @param Order $order
     * @return bool
     * @throws MissingComponentException
     * @author Robin Schambach
     * @since  2.0.16
     */
    public function add($code, Order $order): bool
    {
        $code = CodeHelper::getCode($code);

        if ($code === null || Craft::$app->getRequest()->getIsConsoleRequest()) {
            return false;
        }

        // Codes are stored per order ID, so a cart that hasn't been saved yet needs an ID before the code can be read back.
        if (!$order->id && !Craft::$app->getElements()->saveElement($order, false)) {
            return false;
        }

        // Unlike reads, adding a code starts the session when the visitor doesn't have one yet.
        $codeKeys = $this->getCodeKeys($order);
        $codeKeys[] = $code->codeKey;
        $codeKeys = array_unique($codeKeys);

        SessionHelper::set($this->_getCacheKey($order), $codeKeys);

        return true;
    }

    /**
     * remove a code
     *
     * @param Code|string|int|null $code
     * @param Order $order
     *
     *
     * @return bool
     * @throws MissingComponentException
     * @author Robin Schambach
     * @since  2.0.16
     */
    public function remove($code, Order $order): bool
    {
        $storedCodeKeys = $this->getCodeKeys($order);
        $success = false;

        // Match the stored key first, because a code that has since been disabled or deleted can't be looked up.
        if (is_string($code) && in_array($code, $storedCodeKeys, true)) {
            $removedCodeKey = $code;
        } else {
            $removedCodeKey = CodeHelper::getCode($code)?->codeKey;
        }

        if ($removedCodeKey !== null && $this->_hasSession()) {
            $codeKeys = $storedCodeKeys;

            foreach ($codeKeys as $key => $codeKey) {
                if ($codeKey === $removedCodeKey) {
                    $success = true;
                    unset($codeKeys[$key]);
                }
            }

            SessionHelper::set($this->_getCacheKey($order), $codeKeys);
        }

        return $success;
    }

    /**
     * Get all Codes
     *
     *
     *
     * @throws MissingComponentException
     * @author Robin Schambach
     * @since  2.0.16
     */
    public function getCodeKeys(Order $order): array
    {
        if ($this->_hasSession()) {
            return SessionHelper::get($this->_getCacheKey($order), []) ?? [];
        }

        return [];
    }

    /**
     * Get all Codes
     *
     *
     * @return Code[]
     *
     * @throws MissingComponentException
     * @author Robin Schambach
     * @since  2.0.16
     */
    public function getCodes(Order $order): array
    {
        if ($this->_hasSession() && empty(($codes = $this->getCodeKeys($order))) === false) {
            return Code::find()->codeKey($codes)->all();
        }

        return [];
    }

    /**
     * Set Codes
     *
     *
     *
     * @throws MissingComponentException
     * @author Robin Schambach
     * @since  18.12.2019
     */
    public function setCodes(array $codes, Order $order): bool
    {
        $success = false;

        if ($this->_hasSession()) {
            $codeKeys = [];
            $success = true;

            foreach ($codes as $code) {
                $codeElement = CodeHelper::getCode($code);

                if ($codeElement !== null) {
                    $codeKeys[] = $codeElement->codeKey;
                } else {
                    $success = false;
                }
            }

            SessionHelper::set($this->_getCacheKey($order), $codeKeys);
        }

        return $success;
    }


    // Private Methods
    // =========================================================================

    private function _getCacheKey($order): string
    {
        return self::CODE_KEY . ':' . $order->id;
    }

    private function _hasSession(): bool
    {
        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            return false;
        }

        return SessionHelper::exists();
    }

}
