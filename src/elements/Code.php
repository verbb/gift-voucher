<?php
namespace verbb\giftvoucher\elements;

use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\conditions\CodeConditions;
use verbb\giftvoucher\elements\db\CodeQuery;
use verbb\giftvoucher\events\GenerateCodeEvent;
use verbb\giftvoucher\records\Code as CodeRecord;

use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\elements\actions\Delete;
use craft\elements\actions\Restore;
use craft\elements\db\EagerLoadPlan;
use craft\elements\db\ElementQueryInterface;
use craft\elements\User;
use craft\helpers\ArrayHelper;
use craft\helpers\DateTimeHelper;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use craft\models\FieldLayout;
use craft\validators\DateTimeValidator;

use craft\commerce\Plugin as Commerce;
use craft\commerce\elements\Order;
use craft\commerce\models\LineItem;
use craft\elements\conditions\ElementConditionInterface;
use yii\base\InvalidConfigException;

use DateTime;

class Code extends Element
{
    // Constants
    // =========================================================================

    public const EVENT_GENERATE_CODE_KEY = 'beforeGenerateCodeKey';


    // Static Methods
    // =========================================================================

    public static function trackChanges(): bool
    {
        return true;
    }

    public static function hasContent(): bool
    {
        return true;
    }

    public static function hasStatuses(): bool
    {
        return true;
    }

    public static function find(): CodeQuery
    {
        return new CodeQuery(static::class);
    }

    public static function defineSources(string $context = null): array
    {
        $voucherTypes = GiftVoucher::$plugin->getVoucherTypes()->getAllVoucherTypes();

        $sources = [
            [
                'key' => '*',
                'label' => Craft::t('gift-voucher', 'All voucher types'),
                // No voucher type criteria, so codes whose voucher was permanently deleted are still listed.
                'defaultSort' => ['dateCreated', 'desc'],
            ],
        ];

        $sources[] = ['heading' => Craft::t('gift-voucher', 'Voucher Types')];

        foreach ($voucherTypes as $voucherType) {
            $key = 'voucherType:' . $voucherType->id;

            $sources[] = [
                'key' => $key,
                'label' => $voucherType->name,
                'data' => [
                    'handle' => $voucherType->handle,
                ],
                'criteria' => ['typeId' => $voucherType->id],
            ];
        }

        return $sources;
    }

    public static function eagerLoadingMap(array $sourceElements, string $handle): array|null|false
    {
        $sourceElementIds = ArrayHelper::getColumn($sourceElements, 'id');

        // Leave out codes without a voucher or order. Craft before 5.6.3 can't load an empty ID.
        if ($handle === 'voucher') {
            $map = (new Query())
                ->select('id as source, voucherId as target')
                ->from('{{%giftvoucher_codes}}')
                ->where(['in', 'id', $sourceElementIds])
                ->andWhere(['not', ['voucherId' => null]])
                ->all();

            return [
                'elementType' => Voucher::class,
                'map' => $map,
            ];
        }

        if ($handle === 'order') {
            $map = (new Query())
                ->select('id as source, orderId as target')
                ->from('{{%giftvoucher_codes}}')
                ->where(['in', 'id', $sourceElementIds])
                ->andWhere(['not', ['orderId' => null]])
                ->all();

            return [
                'elementType' => Order::class,
                'map' => $map,
            ];
        }

        return parent::eagerLoadingMap($sourceElements, $handle);
    }

    protected static function defineActions(string $source = null): array
    {
        $actions = [];

        $actions[] = Craft::$app->getElements()->createAction([
            'type' => Delete::class,
            'confirmationMessage' => Craft::t('gift-voucher', 'Are you sure you want to delete the selected codes?'),
            'successMessage' => Craft::t('gift-voucher', 'Codes deleted.'),
        ]);

        // Craft only offers this for trashed codes
        $actions[] = Craft::$app->getElements()->createAction([
            'type' => Restore::class,
            'successMessage' => Craft::t('gift-voucher', 'Codes restored.'),
            'partialSuccessMessage' => Craft::t('gift-voucher', 'Some codes restored.'),
            'failMessage' => Craft::t('gift-voucher', 'Codes not restored.'),
        ]);

        return $actions;
    }

    protected static function defineTableAttributes(): array
    {
        return [
            'codeKey' => ['label' => Craft::t('gift-voucher', 'Code')],
            'voucher' => ['label' => Craft::t('gift-voucher', 'Voucher')],
            'voucherType' => ['label' => Craft::t('gift-voucher', 'Voucher Type')],
            'orderLink' => ['label' => Craft::t('gift-voucher', 'Order')],
            'originalAmount' => ['label' => Craft::t('gift-voucher', 'Original Amount')],
            'currentAmount' => ['label' => Craft::t('gift-voucher', 'Current Amount')],
            'expiryDate' => ['label' => Craft::t('gift-voucher', 'Expiry Date')],
            'dateCreated' => ['label' => Craft::t('gift-voucher', 'Date Created')],
            'dateUpdated' => ['label' => Craft::t('gift-voucher', 'Date Updated')],
        ];
    }

    protected static function defineDefaultTableAttributes(string $source): array
    {
        $attributes = [];

        if ($source === '*') {
            $attributes[] = 'voucherType';
        }

        $attributes[] = 'codeKey';
        $attributes[] = 'voucher';
        $attributes[] = 'dateCreated';
        $attributes[] = 'orderLink';
        $attributes[] = 'currentAmount';
        $attributes[] = 'expiryDate';

        return $attributes;
    }

    protected static function defineSearchableAttributes(): array
    {
        return ['voucherName', 'codeKey', 'orderReference'];
    }

    protected static function defineSortOptions(): array
    {
        return [
            'codeKey' => Craft::t('gift-voucher', 'Code'),
            'originalAmount' => Craft::t('gift-voucher', 'Original Amount'),
            'currentAmount' => Craft::t('gift-voucher', 'Current Amount'),
            'expiryDate' => Craft::t('gift-voucher', 'Expiry Date'),
            'dateCreated' => Craft::t('gift-voucher', 'Date Created'),
            'dateUpdated' => Craft::t('gift-voucher', 'Date Updated'),
        ];
    }

    protected static function prepElementQueryForTableAttribute(ElementQueryInterface $elementQuery, string $attribute): void
    {
        if ($attribute === 'voucher' || $attribute === 'voucherType') {
            // Load every row's voucher in one query, rather than one per row. Match `getVoucher()`, which ignores status.
            $elementQuery->andWith(['voucher', ['status' => null]]);

            return;
        }

        if ($attribute === 'orderLink') {
            // Load every row's order in one query, rather than one per row. Match `getOrder()`, which ignores status.
            $elementQuery->andWith(['order', ['status' => null]]);

            return;
        }

        parent::prepElementQueryForTableAttribute($elementQuery, $attribute);
    }


    // Properties
    // =========================================================================

    public ?int $id = null;
    public ?int $voucherId = null;
    public ?int $orderId = null;
    public ?int $lineItemId = null;
    public ?string $codeKey = null;
    public ?float $originalAmount = null;
    public ?float $currentAmount = null;
    public ?DateTime $expiryDate = null;

    private ?Voucher $_voucher = null;
    private ?Order $_order = null;
    private ?LineItem $_lineItem = null;


    // Public Methods
    // =========================================================================

    public function __toString(): string
    {
        return (string)$this->codeKey;
    }

    public function getName(): string
    {
        return Craft::t('gift-voucher', 'Code');
    }

    public function getUiLabel(): string
    {
        if (Craft::$app->getRequest()->getIsCpRequest() && !Craft::$app->getUser()->checkPermission('giftVoucher-manageCodes')) {
            return Craft::t('gift-voucher', 'Voucher code');
        }

        return parent::getUiLabel();
    }

    public function canView(User $user): bool
    {
        if (parent::canView($user)) {
            return true;
        }

        return $user->can('giftVoucher-manageCodes');
    }

    public function canSave(User $user): bool
    {
        if (parent::canSave($user)) {
            return true;
        }

        return $user->can('giftVoucher-manageCodes');
    }

    public function canDuplicate(User $user): bool
    {
        // A copy would keep the original's code key and order, so codes are created from the code edit page instead
        return false;
    }

    public function canDelete(User $user): bool
    {
        if (parent::canDelete($user)) {
            return true;
        }

        return $user->can('giftVoucher-manageCodes');
    }

    public function canDeleteForSite(User $user): bool
    {
        return $this->canDelete($user);
    }

    public function createAnother(): ?ElementInterface
    {
        return null;
    }

    public function setEagerLoadedElements(string $handle, array $elements, EagerLoadPlan $plan): void
    {
        if ($handle === 'voucher') {
            $this->_voucher = $elements[0] ?? null;

            return;
        }

        if ($handle === 'order') {
            $this->_order = $elements[0] ?? null;

            return;
        }

        parent::setEagerLoadedElements($handle, $elements, $plan);
    }

    public function getVoucher(): ?Voucher
    {
        // Ignore a cached voucher once the code has been reassigned to another one
        if ($this->_voucher && $this->_voucher->id === $this->voucherId) {
            return $this->_voucher;
        }

        if ($this->voucherId) {
            // find disabled vouchers as well, this is only for the CP
            $this->_voucher = Voucher::find()->id($this->voucherId)->status(null)->one();

            return $this->_voucher;
        }

        return null;
    }

    public function getOrder(): ?Order
    {
        if ($this->_order) {
            return $this->_order;
        }

        if ($this->orderId) {
            return $this->_order = Commerce::getInstance()->getOrders()->getOrderById($this->orderId);
        }

        return null;
    }

    public function getOrderReference(): ?string
    {
        if ($order = $this->getOrder()) {
            return $order->reference;
        }

        return null;
    }

    public function getLineItem(): ?LineItem
    {
        if ($this->_lineItem) {
            return $this->_lineItem;
        }

        if ($this->lineItemId) {
            return $this->_lineItem = Commerce::getInstance()->getLineItems()->getLineItemById($this->lineItemId);
        }

        return null;
    }

    public function getVoucherType()
    {
        $voucher = $this->getVoucher();

        if ($voucher) {
            return $voucher->getType();
        }

        return null;
    }

    public function getVoucherName(): string
    {
        return (string)$this->getVoucher();
    }

    public function getAmount(): ?float
    {
        return $this->currentAmount;
    }

    public function getAvailableAmount(): float
    {
        return GiftVoucher::$plugin->getReservations()->getAvailableAmount($this);
    }

    public function getHeldAmount(): float
    {
        if (!$this->id) {
            return 0;
        }

        return GiftVoucher::$plugin->getReservations()->getHeldAmount($this->id);
    }

    public function getFieldLayout(): ?FieldLayout
    {
        return Craft::$app->getFields()->getLayoutByType(self::class);
    }

    public function getRedemptions(): array
    {
        if ($this->id) {
            return GiftVoucher::$plugin->getRedemptions()->getRedemptionsByCodeId($this->id);
        }

        return [];
    }

    public function getReservations(): array
    {
        if ($this->id) {
            return GiftVoucher::$plugin->getReservations()->getActiveReservationsByCodeId($this->id);
        }

        return [];
    }

    public function getPdfUrl(mixed $option = null): string
    {
        return GiftVoucher::$plugin->getPdf()->getPdfUrlForCode($this, $option);
    }

    public function beforeSave(bool $isNew): bool
    {
        if (!parent::beforeSave($isNew)) {
            return false;
        }

        if (!$isNew && $this->id && $this->currentAmount < $this->getHeldAmount()) {
            $this->addError('currentAmount', Craft::t('gift-voucher', 'The current amount cannot be lower than the value held by active checkouts.'));

            return false;
        }

        return true;
    }

    public function beforeDelete(): bool
    {
        if (!parent::beforeDelete()) {
            return false;
        }

        if ($this->id && $this->getHeldAmount() > 0) {
            $this->addError('currentAmount', Craft::t('gift-voucher', 'Release or complete active checkout holds before deleting this code.'));

            return false;
        }

        return true;
    }

    public function afterSave(bool $isNew): void
    {
        if (!$isNew) {
            $codeRecord = CodeRecord::findOne($this->id);

            if (!$codeRecord) {
                throw new InvalidConfigException('Invalid code id: ' . $this->id);
            }
        } else {
            $codeRecord = new CodeRecord();
            $codeRecord->id = $this->id;
        }

        // Staff can reassign a code to another voucher, but the order, line item and code key stay as the code was issued
        $codeRecord->voucherId = $this->voucherId;

        // Codes track changes, so Craft only updates the search index when a searchable attribute is marked as changed
        if (!$isNew && $codeRecord->isAttributeChanged('voucherId', false)) {
            $this->setDirtyAttributes(['voucherName']);
        }

        if ($isNew) {
            $codeRecord->lineItemId = $this->lineItemId;
            $codeRecord->orderId = $this->orderId;

            // Generate a code key if not already set
            $codeRecord->codeKey = $this->codeKey ?? $this->generateCodeKey();

            // set the codeKey to the Code as well to use it directly
            $this->codeKey = $codeRecord->codeKey;
        }

        $codeRecord->originalAmount = $this->originalAmount;
        $codeRecord->currentAmount = $this->currentAmount;
        $codeRecord->expiryDate = $this->expiryDate;

        $defaultExpiry = GiftVoucher::$plugin->getSettings()->expiry;

        // If not specifying an expiry, and we have a default expiry
        if ($isNew && !$codeRecord->expiryDate && $defaultExpiry) {
            $newExpiry = DateTimeHelper::toDateTime(new DateTime());
            $newExpiry->modify('+' . $defaultExpiry . ' month');
            $newExpiry->setTime(0, 0, 0);

            $codeRecord->expiryDate = DateTimeHelper::toIso8601($newExpiry);

            // set the expiry to the Code as well, so it's available straight away and saving the Code again keeps it
            $this->expiryDate = $newExpiry;
        }

        $codeRecord->save(false);

        parent::afterSave($isNew);
    }

    public static function createCondition(): ElementConditionInterface
    {
        return Craft::createObject(CodeConditions::class, [static::class]);
    }

    // Protected Methods
    // =========================================================================

    protected function defineRules(): array
    {
        $rules = parent::defineRules();

        // Craft validates an element before restoring it. A trashed code whose voucher is gone can still be restored, so staff can give it another voucher.
        $rules[] = [['voucherId'], 'required', 'when' => fn(self $code): bool => !$code->trashed];
        $rules[] = [['expiryDate'], DateTimeValidator::class];

        // Only the default scenario, which element saves from code use. Codes::handleValidateLineItem() validates a code in the live scenario before it has amounts, CodesController checks the control panel's amounts itself, and resaves use the essentials scenario so older codes can still be resaved.
        $rules[] = [['originalAmount', 'currentAmount'], 'required', 'message' => Craft::t('gift-voucher', 'Amount is required.'), 'on' => [self::SCENARIO_DEFAULT]];
        $rules[] = [['originalAmount', 'currentAmount'], 'number', 'min' => 0, 'tooSmall' => Craft::t('gift-voucher', 'Enter an amount of 0 or more.'), 'on' => [self::SCENARIO_DEFAULT]];

        return $rules;
    }

    protected function generateCodeKey(): string
    {
        $generateCodeKeyEvent = new GenerateCodeEvent(['code' => $this]);

        // Raising the 'beforeGenerateCodeKey' event
        if ($this->hasEventHandlers(self::EVENT_GENERATE_CODE_KEY)) {
            $this->trigger(self::EVENT_GENERATE_CODE_KEY, $generateCodeKeyEvent);
        }

        // If a plugin provided the code key - use that.
        if ($generateCodeKeyEvent->codeKey !== null) {
            return $generateCodeKeyEvent->codeKey;
        }

        do {
            $codeKey = GiftVoucher::$plugin->getCodes()->generateCodeKey();
        } while (!GiftVoucher::$plugin->getCodes()->isCodeKeyUnique($codeKey));

        return $codeKey;
    }

    protected function attributeHtml(string $attribute): string
    {
        switch ($attribute) {
            case 'voucher':
                {
                    if ($voucher = $this->getVoucher()) {
                        return Html::a(Html::encode((string)$voucher), $voucher->getCpEditUrl());
                    }

                    return '-';
                }
            case 'voucherType':
                {
                    if ($voucherType = $this->getVoucherType()) {
                        return Html::a(Html::encode($voucherType->name), $voucherType->getCpEditUrl());
                    }

                    return '';
                }
            case 'orderLink':
                {

                    if ($order = $this->getOrder()) {
                        return Html::a(Html::encode((string)$order), $order->getCpEditUrl());
                    }

                    return '-';
                }
            case 'currentAmount':
            case 'originalAmount':
                {
                    $code = Commerce::getInstance()->getPaymentCurrencies()->getPrimaryPaymentCurrencyIso();

                    return Craft::$app->getLocale()->getFormatter()->asCurrency($this->$attribute, strtoupper($code));
                }
            case 'expiryDate':
                {
                    return (!$this->expiryDate) ? '∞' : parent::attributeHtml($attribute);
                }
            default:
                {
                    return parent::attributeHtml($attribute);
                }
        }
    }

    protected function cpEditUrl(): ?string
    {
        return UrlHelper::cpUrl('gift-voucher/codes/' . $this->id);
    }
}
