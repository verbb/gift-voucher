<?php
namespace verbb\giftvoucher\controllers;

use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\events\BulkGenerateCodesEvent;

use Craft;
use craft\base\Element;
use craft\helpers\DateTimeHelper;
use craft\helpers\Localization;
use craft\helpers\UrlHelper;
use craft\web\Controller;

use yii\base\Exception;
use yii\web\BadRequestHttpException;
use yii\web\Response;

class CodesController extends Controller
{
    // Constants
    // =========================================================================

    public const EVENT_AFTER_BULK_GENERATE_CODES = 'afterBulkGenerateCodesEvent';
    public const MAX_BULK_GENERATE_CODES = 500;


    // Public Methods
    // =========================================================================

    public function init(): void
    {
        $this->requirePermission('giftVoucher-manageCodes');

        parent::init();
    }

    public function actionEdit(int $codeId = null, Code $code = null): Response
    {
        $variables = [];

        if ($code === null) {
            if ($codeId === null) {
                $code = new Code();
            } else {
                $code = Craft::$app->getElements()->getElementById($codeId, Code::class);

                if (!$code) {
                    $code = new Code();
                }
            }
        }

        $variables['tabs'] = [];
        $tabs = $code->getFieldLayout()->getTabs();

        // prepend the first tab as general setting in case there are no field layout tabs
        if (empty($tabs) === false) {
            $variables['tabs']['general'] = [
                // TODO: Maybe There is a better wording for it ¯\_(ツ)_/¯
                'label' => Craft::t('app', 'Settings'),
                'url' => '#general',
                'class' => $code->getErrors('voucherId') ? 'error' : null,
            ];
        }

        // include each field layout tab
        foreach ($code->getFieldLayout()->getTabs() as $tab) {
            // Do any of the fields on this tab have errors?
            $hasErrors = false;

            // check if there are any errors for this tab
            if ($tab->hasErrors()) {
                foreach ($tab->getCustomFields() as $field) {
                    if ($hasErrors = $code->hasErrors($field->handle . '.*')) {
                        break;
                    }
                }
            }

            $variables['tabs'][$tab->getHtmlId()] = [
                'label' => Craft::t('site', $tab->name),
                'url' => '#' . $tab->getHtmlId(),
                'class' => $hasErrors ? 'error' : null,
            ];
        }

        $variables['title'] = $code->id ? (string)$code : Craft::t('gift-voucher', 'Create a new Code');
        $variables['code'] = $code;
        $variables['voucherElementType'] = Voucher::class;
        $variables['continueEditingUrl'] = 'gift-voucher/codes/{id}';

        return $this->renderTemplate('gift-voucher/codes/_edit', $variables);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();

        $codeId = $this->request->getBodyParam('codeId');

        if ($codeId) {
            $code = Craft::$app->getElements()->getElementById($codeId, Code::class);

            if (!$code) {
                throw new Exception('No code with the ID “{id}”', ['id' => $codeId]);
            }
        } else {
            $code = new Code();
        }

        $voucherIds = $this->request->getBodyParam('voucher');

        if (is_array($voucherIds) && !empty($voucherIds)) {
            $code->voucherId = reset($voucherIds);
        } else {
            $code->voucherId = null;
        }

        $code->id = (int)$this->request->getBodyParam('codeId');
        $code->enabled = (bool)$this->request->getBodyParam('enabled');
        $code->expiryDate = (($date = $this->request->getParam('expiryDate')) !== false ? (DateTimeHelper::toDateTime($date) ?: null) : $code->expiryDate);

        $originalAmount = $this->_normalizeAmount($this->request->getBodyParam('originalAmount'));
        $currentAmount = $this->_normalizeAmount($this->request->getBodyParam('currentAmount'));
        $code->originalAmount = $originalAmount === false ? null : $originalAmount;
        $code->currentAmount = $currentAmount === false ? null : $currentAmount;

        if (!$code->originalAmount) {
            $code->originalAmount = $code->currentAmount;
        }

        // populate fields
        $fieldsLocation = $this->request->getParam('fieldsLocation', 'fields');
        $code->setFieldValuesFromRequest($fieldsLocation);

        // The element's amount rules don't run in the live scenario used below, because the cart validates codes in that scenario before they have amounts
        foreach (['originalAmount' => $originalAmount, 'currentAmount' => $currentAmount] as $attribute => $amount) {
            if ($error = $this->_getAmountError($amount === false ? false : $code->$attribute)) {
                $code->addError($attribute, $error);
            }
        }

        if ($code->hasErrors()) {
            Craft::$app->getSession()->setError(Craft::t('gift-voucher', 'Couldn’t save code.'));
            Craft::$app->getUrlManager()->setRouteParams(['code' => $code]);

            return null;
        }

        // validate fields
        $code->setScenario(Element::SCENARIO_LIVE);

        // Save it
        if (!Craft::$app->getElements()->saveElement($code)) {
            Craft::$app->getSession()->setError(Craft::t('gift-voucher', 'Couldn’t save code.'));
            Craft::$app->getUrlManager()->setRouteParams(['code' => $code]);

            return null;
        }

        Craft::$app->getSession()->setNotice(Craft::t('gift-voucher', 'Code saved.'));

        return $this->redirectToPostedUrl($code);
    }

    public function actionDelete(): ?Response
    {
        $this->requirePostRequest();

        $codeId = Craft::$app->getRequest()->getRequiredBodyParam('codeId');
        $code = Craft::$app->getElements()->getElementById($codeId, Code::class);

        if (!$code) {
            throw new Exception('No code with the ID “{id}”', ['id' => $codeId]);
        }

        if (Craft::$app->getElements()->deleteElement($code)) {
            if (Craft::$app->getRequest()->getAcceptsJson()) {
                return $this->asJson(['success' => true]);
            }

            Craft::$app->getSession()->setNotice(Craft::t('gift-voucher', 'Code deleted.'));

            return $this->redirectToPostedUrl($code);
        }

        if (Craft::$app->getRequest()->getAcceptsJson()) {
            return $this->asJson(['success' => false]);
        }

        Craft::$app->getSession()->setError(Craft::t('gift-voucher', 'Couldn’t delete code.'));
        Craft::$app->getUrlManager()->setRouteParams(['code' => $code]);

        return null;
    }

    public function actionReleaseReservation(): ?Response
    {
        $this->requirePostRequest();

        $reservationId = $this->request->getRequiredBodyParam('reservationId');

        if (!GiftVoucher::$plugin->getReservations()->releaseReservation((int)$reservationId, 'Released manually from the control panel.')) {
            throw new BadRequestHttpException('This gift voucher hold is no longer active.');
        }

        Craft::$app->getSession()->setNotice(Craft::t('gift-voucher', 'Gift voucher hold released.'));

        return $this->redirectToPostedUrl();
    }

    public function actionRetryReservation(): ?Response
    {
        $this->requirePostRequest();

        $reservationId = (int)$this->request->getRequiredBodyParam('reservationId');
        $reservation = GiftVoucher::$plugin->getReservations()->getActiveReservationById($reservationId);
        $order = $reservation?->order;

        if (!$reservation || !$order || !$order->isCompleted) {
            throw new BadRequestHttpException('Only a completed order with an active gift voucher hold can be reconciled.');
        }

        GiftVoucher::$plugin->getReservations()->redeemOrder($order);
        Craft::$app->getSession()->setNotice(Craft::t('gift-voucher', 'Gift voucher redemption reconciled.'));

        return $this->redirectToPostedUrl();
    }

    public function actionBulkGenerate(): Response
    {
        $this->requirePermission('giftVoucher-bulkGenerateCodes');

        $variables = Craft::$app->getUrlManager()->getRouteParams();
        $variables['voucherElementType'] = Voucher::class;
        $variables['maxBulkGenerateCodes'] = self::MAX_BULK_GENERATE_CODES;

        return $this->renderTemplate('gift-voucher/codes/_bulk-generate', $variables);
    }

    public function actionBulkGenerateSubmit(): ?Response
    {
        $this->requirePermission('giftVoucher-bulkGenerateCodes');
        $this->requirePostRequest();

        $voucherId = null;
        $errors = [];
        $amount = $this->request->getBodyParam('amount');
        $voucherAmount = $this->_normalizeAmount($this->request->getBodyParam('voucherAmount'));
        $voucher = null;

        if (is_string($amount)) {
            $amount = filter_var($amount, FILTER_VALIDATE_FLOAT);
        } elseif (!is_int($amount)) {
            $amount = false;
        }

        if (
            $amount === false ||
            !is_finite((float)$amount) ||
            floor((float)$amount) !== (float)$amount ||
            $amount < 1 ||
            $amount > self::MAX_BULK_GENERATE_CODES
        ) {
            $amount = false;
        } else {
            $amount = (int)$amount;
        }

        $voucherIds = $this->request->getBodyParam('voucher');

        if (!empty($voucherIds) && is_array($voucherIds)) {
            $voucherId = reset($voucherIds);
            $voucher = GiftVoucher::$plugin->getVouchers()->getVoucherById($voucherId);
        }

        $expiryDate = $this->request->getBodyParam('expiryDate') ? (DateTimeHelper::toDateTime($this->request->getBodyParam('expiryDate')) ?: null) : null;

        if ($amount === false) {
            $errors['amount'][] = Craft::t('gift-voucher', 'Generate between 1 and {max} voucher codes at a time.', [
                'max' => self::MAX_BULK_GENERATE_CODES,
            ]);
        }

        if ($voucherAmount === false) {
            $errors['voucherAmount'][] = Craft::t('gift-voucher', 'Enter a valid amount.');
        } elseif (!($voucherAmount > 0)) {
            $errors['voucherAmount'][] = Craft::t('gift-voucher', 'Choose the amount the voucher code is worth.');
        }

        if (!$voucher) {
            $errors['voucher'][] = Craft::t('gift-voucher', 'Select a voucher to assign the codes to.');
        }

        if (!empty($errors)) {
            Craft::$app->getSession()->setError(Craft::t('gift-voucher', 'Failed generating voucher codes.'));

            Craft::$app->getUrlManager()->setRouteParams([
                'errors' => $errors,
            ]);

            return null;
        }

        $baseCode = new Code();
        $baseCode->voucherId = $voucherId;
        $baseCode->enabled = true;
        $baseCode->currentAmount = $voucherAmount;
        $baseCode->originalAmount = $baseCode->currentAmount;
        $baseCode->expiryDate = $expiryDate;

        $savedCodes = [];

        for ($i = 0; $i < $amount; $i++) {
            $code = clone $baseCode;

            if (!Craft::$app->getElements()->saveElement($code)) {
                Craft::$app->getSession()->setError(Craft::t('gift-voucher', 'Couldn’t save code.'));

                return null;
            }

            $savedCodes[] = $code;
        }

        $bulkGenerateCodesEvent = new BulkGenerateCodesEvent(['codes' => $savedCodes]);

        // Raising the 'afterBulkGenerateCodesEvent' event
        if ($this->hasEventHandlers(self::EVENT_AFTER_BULK_GENERATE_CODES)) {
            $this->trigger(self::EVENT_AFTER_BULK_GENERATE_CODES, $bulkGenerateCodesEvent);
        }

        Craft::$app->getSession()->setNotice(Craft::t('gift-voucher', 'Voucher codes generated.'));

        return $this->redirect(UrlHelper::url('gift-voucher/codes/bulk-generate-success', [
            'savedCodes' => implode('_', array_map(fn($code): int => $code->id, $savedCodes)),
        ]));
    }


    // Private Methods
    // =========================================================================

    /**
     * Amounts are entered in the user's formatting locale, the same way voucher prices are.
     * Returns null for a blank amount and false for input that isn't a number.
     */
    private function _normalizeAmount(mixed $value): float|false|null
    {
        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            return false;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        $value = Localization::normalizeNumber($value);

        if (!is_numeric($value) || !is_finite((float)$value)) {
            return false;
        }

        return (float)$value;
    }

    private function _getAmountError(float|false|null $amount): ?string
    {
        if ($amount === false) {
            return Craft::t('gift-voucher', 'Enter a valid amount.');
        }

        if ($amount === null) {
            return Craft::t('gift-voucher', 'Amount is required.');
        }

        if ($amount < 0) {
            return Craft::t('gift-voucher', 'Enter an amount of 0 or more.');
        }

        return null;
    }
}
