<?php
namespace verbb\giftvoucher\services;

use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\events\MatchCodeEvent;
use verbb\giftvoucher\events\PopulateCodeFromLineItemEvent;
use verbb\giftvoucher\helpers\CodeHelper;
use verbb\giftvoucher\models\Settings;

use Craft;
use craft\base\Element;
use craft\events\ConfigEvent;
use craft\helpers\Json;
use craft\helpers\ProjectConfig as ProjectConfigHelper;
use craft\helpers\StringHelper;
use craft\models\FieldLayout;

use craft\commerce\elements\Order;
use craft\commerce\enums\LineItemType;
use craft\commerce\events\ProcessPaymentEvent;
use craft\commerce\models\LineItem;
use craft\commerce\Plugin as Commerce;
use craft\commerce\queue\jobs\SendEmail;

use yii\base\ActionEvent;
use yii\base\Component;
use yii\base\Event;
use yii\base\Exception;
use yii\base\InvalidConfigException;
use yii\base\ModelEvent;
use yii\queue\ExecEvent;
use yii\web\BadRequestHttpException;

use DateTime;
use Throwable;

class Codes extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_BEFORE_MATCH_CODE = 'beforeMatchCode';

    /**
     * This event is fired when a new Code is created after an order is complete
     * to give users a chance to modify the field layout
     */
    public const EVENT_POPULATE_CODE_FROM_LINE_ITEM = 'populateCodeFromLineItem';

    public const CONFIG_FIELDLAYOUT_KEY = 'giftVoucher.codes.fieldLayouts';


    // Properties
    // =========================================================================

    private array $_usedCodeKeys = [];
    private int $_repeatedCodeKeys = 0;
    private ?FieldLayout $_invalidFieldLayout = null;


    // Public Methods
    // =========================================================================

    public function getCodeById(int $codeId, ?int $siteId = null): ?Code
    {
        /* @noinspection PhpIncompatibleReturnTypeInspection */
        return Craft::$app->getElements()->getElementById($codeId, Code::class, $siteId);
    }

    /**
     * Commerce queues an order's emails before its codes are created, so a queue worker could send them too early. Lock
     * the order until its codes exist.
     */
    public function handleBeforeCompleteOrder(Event $event): void
    {
        /** @var Order $order */
        $order = $event->sender;

        foreach ($order->getLineItems() as $lineItem) {
            // Custom line items don't have a purchasable, and throw when asked for one.
            if ($lineItem->type === LineItemType::Purchasable && $lineItem->getPurchasable() instanceof Voucher) {
                Craft::$app->getMutex()->acquire(self::_getOrderLockName((int)$order->id));

                return;
            }
        }
    }

    public function handleBeforeQueueJob(ExecEvent $event): void
    {
        if (!$event->job instanceof SendEmail) {
            return;
        }

        $mutex = Craft::$app->getMutex();
        $lockName = self::_getOrderLockName($event->job->orderId);

        // Send the email anyway if it takes longer than this, as the job itself is only allowed 60 seconds.
        if ($mutex->acquire($lockName, 30)) {
            $mutex->release($lockName);
        }
    }

    public static function handleCompletedOrder(Event $event): void
    {
        try {
            /** @var Order $order */
            $order = $event->sender;

            foreach ($order->lineItems as $lineItem) {
                // Commerce throws when asked for a custom line item's purchasable, which would skip redemption below.
                if ($lineItem->type === LineItemType::Custom) {
                    continue;
                }

                $purchasable = $lineItem->purchasable ?? null;
                $quantity = $lineItem->qty;

                if ($purchasable && $purchasable instanceof Voucher) {
                    for ($i = 0; $i < $quantity; $i++) {
                        GiftVoucher::info('Adding {id} to code storage', [
                            'id' => $lineItem->id,
                        ]);

                        $success = GiftVoucher::$plugin->getCodes()->codeVoucherByOrder($purchasable, $order, $lineItem);

                        if (!$success) {
                            $error = Craft::t('app', 'Unable to save voucher: “{errors}”.', [
                                'errors' => Json::encode($purchasable->getErrors()),
                            ]);

                            GiftVoucher::error($error);
                        }
                    }
                }
            }

            // Saved adjustments remain available when an off-site callback has no browser session.
            GiftVoucher::$plugin->getReservations()->redeemOrder($order);
            GiftVoucher::$plugin->getCodeStorage()->setCodes([], $order);
        } catch (Throwable $e) {
            $error = Craft::t('app', 'Unable to complete gift voucher order: “{message}” {file}:{line}', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            GiftVoucher::error($error);
        } finally {
            Craft::$app->getMutex()->release(self::_getOrderLockName((int)$event->sender->id));
        }
    }

    public function isCodeKeyUnique(string $codeKey): bool
    {
        if (!CodeHelper::isCodeKeyUsed($codeKey)) {
            $this->_usedCodeKeys = [];
            $this->_repeatedCodeKeys = 0;

            return true;
        }

        // Keys are generated in a loop until one is unique. When the loop only comes back to keys that are used, it never
        // ends and the customer's checkout hangs, so stop it. A loop that still finds new keys to try can carry on.
        if (!isset($this->_usedCodeKeys[$codeKey])) {
            $this->_usedCodeKeys[$codeKey] = true;
            $this->_repeatedCodeKeys = 0;
        } elseif (++$this->_repeatedCodeKeys >= max(1000, count($this->_usedCodeKeys) * 20)) {
            $this->_usedCodeKeys = [];
            $this->_repeatedCodeKeys = 0;

            throw new Exception('Unable to find an unused code key. Every key that was tried belongs to another code, which can be disabled or in the trash.');
        }

        return false;
    }

    /**
     * Create a Code after an Order is completed
     *
     *
     * @throws Throwable
     */
    public function codeVoucherByOrder(Voucher $voucher, Order $order, LineItem $lineItem): bool
    {
        $success = false;

        try {
            $code = new Code();
            $code->voucherId = $voucher->id;
            $code->orderId = $order->id;
            $code->lineItemId = $lineItem->id;

            $code->originalAmount = $lineItem->price;
            $code->currentAmount = $lineItem->price;

            // add the field layout fields
            $customFields = $this->populateCodeByLineItem($code, $lineItem);

            // give plugins a chance to change/modify it
            if ($this->hasEventHandlers(self::EVENT_POPULATE_CODE_FROM_LINE_ITEM)) {
                $this->trigger(self::EVENT_POPULATE_CODE_FROM_LINE_ITEM, new PopulateCodeFromLineItemEvent([
                    'code' => $code,
                    'order' => $order,
                    'lineItem' => $lineItem,
                    'customFields' => $customFields,
                    'voucher' => $voucher,
                ]));
            }

            // TODO: Maybe set the scenario to live to validate the custom fields
            // we already validate the line item before it can be added to the cart -> they are fine the moment
            // they are added but what's the proper scenario if a client changes the required fields between creating a
            // line item and completing the order ¯\_(ツ)_/¯
            // $code->setScenario(Element::SCENARIO_LIVE);

            $success = Craft::$app->getElements()->saveElement($code, false);

            if (!$success) {
                GiftVoucher::error('Unable to save code: “{errors}”.', [
                    'errors' => Json::encode($code->getErrors()),
                ]);
            }
        } catch (Throwable $e) {
            $error = Craft::t('app', 'Unable to save voucher code for order: “{message}” {file}:{line}', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            GiftVoucher::error($error);
        }

        return $success;
    }

    /**
     * Populates a Code by LineItem options and return the valid custom fields
     *
     *
     */
    public function populateCodeByLineItem(Code $code, LineItem $lineItem): array
    {
        $settings = GiftVoucher::$plugin->getSettings();

        $validFields = [];

        // Grab the options from the lineItems, those may contain the field values
        $options = $lineItem->getOptions() ?? [];

        if ($fieldLayout = $code->getFieldLayout()) {
            if ($fields = $fieldLayout->getCustomFields()) {
                foreach ($fields as $field) {
                    $fieldHandle = $field->handle;

                    if (isset($options[$fieldHandle])) {
                        $code->setFieldValue($fieldHandle, $options[$fieldHandle]);
                        $validFields[$fieldHandle] = $options[$fieldHandle];
                    }
                }
            }
        }

        return $validFields;
    }

    /**
     * Validate Line Items that are Vouchers based on required Field Layout Fields
     */
    public function handleValidateLineItem(ModelEvent $event): void
    {
        /** @var LineItem $lineItem */
        $lineItem = $event->sender;

        if ($lineItem->type === LineItemType::Custom) {
            return;
        }

        // Codes for a completed order were generated at checkout, so a later code field layout change mustn't stop the order being updated
        if ($lineItem->getOrder()?->isCompleted) {
            return;
        }

        $purchasable = $lineItem->getPurchasable();

        // make sure it's a Voucher
        if ($purchasable instanceof Voucher) {
            // try to create a new Code based on the LineItem
            $code = new Code();
            $code->voucherId = $purchasable->id;
            $this->populateCodeByLineItem($code, $lineItem);
            $code->setScenario(Element::SCENARIO_LIVE);

            // if validation fails it means you can't create a code with the current settings
            if ($code->validate() === false) {
                // invalidate it -> let users know about missing/wrong fields
                $lineItem->addErrors($code->getErrors());

                $event->isValid = false;
            }
        }
    }

    public function validateOrderQuantity(Order $order): bool
    {
        // Completed orders may still need outstanding payments or administrative updates.
        if ($order->isCompleted) {
            return true;
        }

        $limit = GiftVoucher::$plugin->getSettings()->maxVoucherCodesPerOrder;

        if ($limit < 1) {
            throw new InvalidConfigException('maxVoucherCodesPerOrder must be a positive integer.');
        }

        $remaining = $limit;

        foreach ($order->getLineItems() as $lineItem) {
            if ($lineItem->type === LineItemType::Custom || !$lineItem->getPurchasable() instanceof Voucher) {
                continue;
            }

            // Subtract from the allowance so extreme quantities cannot overflow a running total.
            $quantity = max(0, $lineItem->qty);

            if ($quantity > $remaining) {
                $order->addError('giftVoucher', Craft::t('gift-voucher', 'An order can contain at most {limit} gift vouchers.', [
                    'limit' => $limit,
                ]));

                return false;
            }

            $remaining -= $quantity;
        }

        return true;
    }

    public function handleValidateOrder(ModelEvent $event): void
    {
        if (!$this->validateOrderQuantity($event->sender)) {
            $event->isValid = false;
        }
    }

    public function handleBeforeProcessPayment(ProcessPaymentEvent $event): void
    {
        if (!$this->validateOrderQuantity($event->order)) {
            $event->isValid = false;

            // Stop subsequent handlers from reserving voucher value for a rejected checkout.
            $event->handled = true;
        }
    }

    public function handleBeforeCartAction(ActionEvent $event): void
    {
        $request = $event->sender->request;

        if ($event->action->id !== 'complete' || !$request->getIsPost()) {
            return;
        }

        // Commerce's checkout-without-payment action completes before validating the cart.
        $number = $request->getBodyParam('number');

        if ($number !== null && !is_string($number)) {
            throw new BadRequestHttpException('The order number must be a string.');
        }

        $order = $number ? Order::find()->number($number)->isCompleted(false)->one() : Commerce::getInstance()->getCarts()->getCart();

        if ($order && !$this->validateOrderQuantity($order)) {
            throw new BadRequestHttpException($order->getFirstError('giftVoucher'));
        }
    }

    public function generateCodeKey(): string
    {
        $codeAlphabet = GiftVoucher::$plugin->getSettings()->codeKeyCharacters;
        $keyLength = GiftVoucher::$plugin->getSettings()->codeKeyLength;

        // A length below 1 (saved before the setting was validated, or set in the config file) would generate an
        // empty key, which is never unique after the first code. Use the default length instead.
        if ($keyLength < 1) {
            $keyLength = (new Settings())->codeKeyLength;
        }

        // Pick whole characters, so multibyte characters such as Å never produce invalid UTF-8 keys.
        $characters = mb_str_split($codeAlphabet);

        // A blank value (saved before the setting was validated, or set in the config file) has nothing to pick from.
        if (!$characters) {
            $characters = mb_str_split((new Settings())->codeKeyCharacters);
        }

        $codeKey = '';

        for ($i = 0; $i < $keyLength; $i++) {
            $codeKey .= $characters[random_int(0, count($characters) - 1)];
        }

        return $codeKey;
    }

    public function matchCode($codeKey, &$error = '', ?Order $order = null): bool
    {
        $code = is_string($codeKey) ? CodeHelper::getCodeByKey($codeKey) : Code::findOne(['codeKey' => $codeKey]);

        if ($this->hasEventHandlers(self::EVENT_BEFORE_MATCH_CODE)) {
            $event = new MatchCodeEvent([
                'code' => $code,
                'codeKey' => $codeKey,
            ]);
            $this->trigger(self::EVENT_BEFORE_MATCH_CODE, $event);

            if (!$event->isValid || !empty($event->error)) {
                $error = $event->error ?: Craft::t('gift-voucher', 'Voucher code is not valid');

                return false;
            }
        }

        // Check if valid
        if (!$code) {
            $error = Craft::t('gift-voucher', 'Voucher code is not valid');

            return false;
        }

        // The adjuster ignores a code whose voucher is deleted or trashed, or isn't on the current site or in the order's
        // store, so reject it here rather than add it to the cart without a discount.
        if (!$this->canUseCode($code, $order)) {
            $error = Craft::t('gift-voucher', 'Voucher code is not valid');

            return false;
        }

        // Check if voucher has an amount left
        if (GiftVoucher::$plugin->getReservations()->getAvailableAmount($code, $order) <= 0) {
            $error = Craft::t('gift-voucher', 'Voucher code has no amount left');

            return false;
        }

        // Check for expiry date
        $today = new DateTime();

        if ($code->expiryDate && $code->expiryDate->format('Ymd') < $today->format('Ymd')) {
            $error = Craft::t('gift-voucher', 'Voucher code is out of date');

            return false;
        }

        return true;
    }

    /**
     * Whether a code's voucher exists, and is on the current site or a site of the order's store. The sites of a store
     * share a cart, so a code has to work on all of them even when its voucher type is only enabled for some.
     */
    public function canUseCode(Code $code, ?Order $order = null): bool
    {
        $voucher = $code->getVoucher();

        if (!$voucher) {
            return false;
        }

        if ($voucher->siteId === Craft::$app->getSites()->getCurrentSite()->id) {
            return true;
        }

        $store = $order?->getStore() ?? Commerce::getInstance()->getStores()->getCurrentStore();
        $siteIds = $store->getSites()->filter()->pluck('id')->all();

        return $siteIds && Voucher::find()->id($voucher->id)->siteId($siteIds)->unique()->status(null)->exists();
    }

    public function handleChangedFieldLayout(ConfigEvent $event): void
    {
        $data = $event->newValue;

        ProjectConfigHelper::ensureAllFieldsProcessed();
        $fieldsService = Craft::$app->getFields();

        if (empty($data) || empty($config = reset($data))) {
            // Delete the field layout
            $fieldsService->deleteLayoutsByType(Code::class);

            return;
        }

        // Save the field layout
        $layout = FieldLayout::createFromConfig(reset($data));
        $layout->id = $fieldsService->getLayoutByType(Code::class)->id;
        $layout->type = Code::class;
        $layout->uid = key($data);

        // Save it even when it's invalid, so the site always matches the project config. The control panel checks a layout
        // before it gets here.
        $fieldsService->saveLayout($layout, false);
    }

    public function pruneDeletedField($event): void
    {
        $field = $event->field;
        $fieldUid = $field->uid;

        $projectConfig = Craft::$app->getProjectConfig();
        $layoutData = $projectConfig->get(self::CONFIG_FIELDLAYOUT_KEY);

        // Prune the UID from field layouts.
        if (is_array($layoutData)) {
            foreach ($layoutData as $layoutUid => $layout) {
                if (!empty($layout['tabs'])) {
                    foreach ($layout['tabs'] as $tabUid => $tab) {
                        $projectConfig->remove(self::CONFIG_FIELDLAYOUT_KEY . '.' . $layoutUid . '.tabs.' . $tabUid . '.fields.' . $fieldUid);
                    }
                }
            }
        }
    }

    public function handleDeletedFieldLayout(ConfigEvent $event): void
    {
        Craft::$app->getFields()->deleteLayoutsByType(Code::class);
    }

    /**
     * Whether the code field layout posted with the plugin's settings can be saved. This runs before the settings save,
     * because `saveFieldLayout()` runs after them, when it's too late to refuse.
     */
    public function validateFieldLayout(): bool
    {
        if (Craft::$app->getRequest()->getBodyParam('settings.fieldLayout') === null) {
            return true;
        }

        $fieldLayout = Craft::$app->getFields()->assembleLayoutFromPost('settings');

        // Before 5.8, Craft only looks for matching handles when some are reserved. It never lets a field use this one.
        $fieldLayout->reservedFieldHandles = ['id'];

        if ($fieldLayout->validate()) {
            return true;
        }

        $this->_invalidFieldLayout = $fieldLayout;

        return false;
    }

    /**
     * The code field layout that couldn't be saved in this request, so the settings page can show it with its errors.
     */
    public function getInvalidFieldLayout(): ?FieldLayout
    {
        return $this->_invalidFieldLayout;
    }

    public function saveFieldLayout(): void
    {
        // Only the settings section that renders the layout designer posts a layout. Other sections, such as Emails, must
        // keep the stored layout instead of saving an empty one, which would delete the layout and its field values.
        if (Craft::$app->getRequest()->getBodyParam('settings.fieldLayout') === null) {
            return;
        }

        $projectConfig = Craft::$app->getProjectConfig();
        $fieldLayoutUid = StringHelper::UUID();

        $fieldLayout = Craft::$app->getFields()->assembleLayoutFromPost('settings');
        $layoutData = $projectConfig->get(self::CONFIG_FIELDLAYOUT_KEY) ?? [];

        if ($layoutData) {
            $fieldLayoutUid = array_keys($layoutData)[0];
        }

        $configData = [$fieldLayoutUid => $fieldLayout->getConfig()];

        $projectConfig->set(self::CONFIG_FIELDLAYOUT_KEY, $configData);
    }


    // Private Methods
    // =========================================================================

    private static function _getOrderLockName(int $orderId): string
    {
        return 'giftVoucherOrderCodes:' . $orderId;
    }
}
