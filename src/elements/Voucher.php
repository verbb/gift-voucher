<?php
namespace verbb\giftvoucher\elements;

use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\db\VoucherQuery;
use verbb\giftvoucher\events\CustomizeVoucherSnapshotDataEvent;
use verbb\giftvoucher\events\CustomizeVoucherSnapshotFieldsEvent;
use verbb\giftvoucher\models\VoucherType;
use verbb\giftvoucher\records\Voucher as VoucherRecord;

use Craft;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\elements\actions\Delete;
use craft\elements\actions\Restore;
use craft\elements\db\EagerLoadPlan;
use craft\elements\db\ElementQueryInterface;
use craft\elements\User;
use craft\helpers\ArrayHelper;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Html;
use craft\helpers\Localization;
use craft\helpers\UrlHelper;
use craft\models\FieldLayout;
use craft\services\ElementSources;
use craft\validators\DateTimeValidator;

use craft\commerce\Plugin as Commerce;
use craft\commerce\base\Purchasable;
use craft\commerce\elements\Order;
use craft\commerce\helpers\Currency;
use craft\commerce\models\LineItem;
use craft\commerce\models\ShippingCategory;
use craft\commerce\models\TaxCategory;

use yii\base\Exception;
use yii\base\InvalidConfigException;
use yii\validators\Validator;

use DateTime;

class Voucher extends Purchasable
{
    // Constants
    // =========================================================================

    public const STATUS_LIVE = 'live';
    public const STATUS_PENDING = 'pending';
    public const STATUS_EXPIRED = 'expired';

    public const EVENT_BEFORE_CAPTURE_VOUCHER_SNAPSHOT = 'beforeCaptureVoucherSnapshot';
    public const EVENT_AFTER_CAPTURE_VOUCHER_SNAPSHOT = 'afterCaptureVoucherSnapshot';


    // Static Methods
    // =========================================================================

    public static function displayName(): string
    {
        return Craft::t('gift-voucher', 'Gift Voucher');
    }

    public static function hasTitles(): bool
    {
        return true;
    }

    public static function hasUris(): bool
    {
        return true;
    }

    public static function hasStatuses(): bool
    {
        return true;
    }

    public static function statuses(): array
    {
        return [
            self::STATUS_LIVE => Craft::t('gift-voucher', 'Live'),
            self::STATUS_PENDING => Craft::t('gift-voucher', 'Pending'),
            self::STATUS_EXPIRED => Craft::t('gift-voucher', 'Expired'),
            // Kept so existing status conditions that use Enabled still work.
            self::STATUS_ENABLED => Craft::t('gift-voucher', 'Enabled'),
            self::STATUS_DISABLED => Craft::t('gift-voucher', 'Disabled'),
        ];
    }

    public static function isLocalized(): bool
    {
        return true;
    }

    public static function find(): VoucherQuery
    {
        return new VoucherQuery(static::class);
    }

    public static function defineSources(?string $context = null): array
    {
        if ($context === 'index') {
            $voucherTypes = GiftVoucher::$plugin->getVoucherTypes()->getEditableVoucherTypes();
            $editable = true;
        } else {
            $voucherTypes = GiftVoucher::$plugin->getVoucherTypes()->getAllVoucherTypes();
            $editable = false;
        }

        $voucherTypeIds = [];

        foreach ($voucherTypes as $voucherType) {
            $voucherTypeIds[] = $voucherType->id;
        }

        $sources = [
            [
                'key' => '*',
                'label' => Craft::t('gift-voucher', 'All vouchers'),
                'criteria' => [
                    'typeId' => $voucherTypeIds,
                    'editable' => $editable,
                ],
                'defaultSort' => ['postDate', 'desc'],
            ],
        ];

        $sources[] = ['heading' => Craft::t('gift-voucher', 'Voucher Types')];

        foreach ($voucherTypes as $voucherType) {
            $key = 'voucherType:' . $voucherType->uid;
            $canEditVouchers = Craft::$app->getUser()->checkPermission('giftVoucher-manageVoucherType:' . $voucherType->uid);

            $sources[$key] = [
                'key' => $key,
                'label' => $voucherType->name,
                'data' => [
                    'handle' => $voucherType->handle,
                    // Sources used to be keyed by ID, and the browser may have index settings saved under that key
                    'legacy-key' => 'voucherType:' . $voucherType->id,
                    'editable' => $canEditVouchers,
                ],
                'criteria' => ['typeId' => $voucherType->id, 'editable' => $editable],
            ];
        }

        return $sources;
    }

    public static function findSource(string $sourceKey, ?string $context): ?array
    {
        // Craft only asks for keys it can't match itself. Field settings, links and custom code can still have an old one.
        $currentKey = GiftVoucher::$plugin->getVoucherTypes()->getCurrentSourceKey($sourceKey);

        if ($currentKey) {
            foreach (static::sources($context ?? ElementSources::CONTEXT_INDEX) as $source) {
                if (($source['key'] ?? null) === $currentKey) {
                    return $source;
                }
            }
        }

        return parent::findSource($sourceKey, $context);
    }

    public static function eagerLoadingMap(array $sourceElements, string $handle): array|null|false
    {
        if ($handle === 'existingCodes') {
            $userId = Craft::$app->getUser()->getId();

            if ($userId) {
                $sourceElementIds = ArrayHelper::getColumn($sourceElements, 'id');

                $map = (new Query())
                    ->select('voucherId as source, id as target')
                    ->from('{{%giftvoucher_codes}}')
                    ->where(['in', 'voucherId', $sourceElementIds])
                    ->andWhere(['userId' => $userId])
                    ->all();

                return [
                    'elementType' => Code::class,
                    'map' => $map,
                ];
            }
        }

        return parent::eagerLoadingMap($sourceElements, $handle);
    }

    protected static function defineActions(?string $source = null): array
    {
        $actions = [];

        $actions[] = Craft::$app->getElements()->createAction([
            'type' => Delete::class,
            'confirmationMessage' => Craft::t('gift-voucher', 'Are you sure you want to delete the selected vouchers?'),
            'successMessage' => Craft::t('gift-voucher', 'Vouchers deleted.'),
        ]);

        // Craft only offers this for trashed vouchers
        $actions[] = Craft::$app->getElements()->createAction([
            'type' => Restore::class,
            'successMessage' => Craft::t('gift-voucher', 'Vouchers restored.'),
            'partialSuccessMessage' => Craft::t('gift-voucher', 'Some vouchers restored.'),
            'failMessage' => Craft::t('gift-voucher', 'Vouchers not restored.'),
        ]);

        return $actions;
    }

    protected static function defineTableAttributes(): array
    {
        return [
            'title' => ['label' => Craft::t('gift-voucher', 'Title')],
            'type' => ['label' => Craft::t('gift-voucher', 'Type')],
            'slug' => ['label' => Craft::t('gift-voucher', 'Slug')],
            'sku' => ['label' => Craft::t('gift-voucher', 'SKU')],
            'price' => ['label' => Craft::t('gift-voucher', 'Price')],
            'postDate' => ['label' => Craft::t('gift-voucher', 'Post Date')],
            'expiryDate' => ['label' => Craft::t('gift-voucher', 'Expiry Date')],
        ];
    }

    protected static function defineDefaultTableAttributes(string $source): array
    {
        $attributes = [];

        if ($source === '*') {
            $attributes[] = 'type';
        }

        $attributes[] = 'postDate';
        $attributes[] = 'expiryDate';

        return $attributes;
    }

    protected static function defineSearchableAttributes(): array
    {
        return ['title'];
    }

    protected static function defineSortOptions(): array
    {
        return [
            'title' => Craft::t('gift-voucher', 'Title'),
            'postDate' => Craft::t('gift-voucher', 'Post Date'),
            'expiryDate' => Craft::t('gift-voucher', 'Expiry Date'),
            'price' => Craft::t('gift-voucher', 'Price'),
        ];
    }


    // Properties
    // =========================================================================

    public ?int $id = null;
    public ?int $typeId = null;
    public ?int $taxCategoryId = null;
    public ?int $shippingCategoryId = null;
    public ?DateTime $postDate = null;
    public ?DateTime $expiryDate = null;
    public ?string $sku = null;
    public ?float $price = null;
    public ?float $customAmount = null;
    public bool $promotable = true;
    public bool $availableForPurchase = true;

    private ?string $_generatedSku = null;
    private ?VoucherType $_voucherType = null;
    private ?array $_existingCodes = null;
    private ?string $_invalidPrice = null;


    // Public Methods
    // =========================================================================

    public function __toString(): string
    {
        return (string)$this->title;
    }

    public function getName(): ?string
    {
        return $this->title;
    }

    public function canView(User $user): bool
    {
        if (parent::canView($user)) {
            return true;
        }

        try {
            $voucherType = $this->getType();
        } catch (\Exception) {
            return false;
        }

        return $voucherType !== null && $user->can('giftVoucher-manageVoucherType:' . $voucherType->uid);
    }

    public function canSave(User $user): bool
    {
        if (parent::canSave($user)) {
            return true;
        }

        try {
            $voucherType = $this->getType();
        } catch (\Exception) {
            return false;
        }

        return $voucherType !== null && $user->can('giftVoucher-manageVoucherType:' . $voucherType->uid);
    }

    public function canDuplicate(User $user): bool
    {
        if (parent::canDuplicate($user)) {
            return true;
        }

        try {
            $voucherType = $this->getType();
        } catch (\Exception) {
            return false;
        }

        return $voucherType !== null && $user->can('giftVoucher-manageVoucherType:' . $voucherType->uid);
    }

    public function canDelete(User $user): bool
    {
        if (parent::canDelete($user)) {
            return true;
        }

        try {
            $voucherType = $this->getType();
        } catch (\Exception) {
            return false;
        }

        return $voucherType !== null && $user->can('giftVoucher-manageVoucherType:' . $voucherType->uid);
    }

    public function canDeleteForSite(User $user): bool
    {
        return $this->canDelete($user);
    }

    public function createAnother(): ?ElementInterface
    {
        return null;
    }

    /**
     * Kept for existing callers. Craft reads the static `statuses()` for the index status menu and status conditions.
     */
    public function getStatuses(): array
    {
        return static::statuses();
    }

    public function setEagerLoadedElements(string $handle, array $elements, EagerLoadPlan $plan): void
    {
        if ($handle === 'existingCodes') {
            $this->_existingCodes = $elements;

            return;
        }

        parent::setEagerLoadedElements($handle, $elements, $plan);
    }

    public function setAttributes($values, $safeOnly = true): void
    {
        // The index's Price input posts the amount along with the locale it was entered in. Craft only calls `setAttributesFromRequest()` for it from 5.9, but every version ends up here.
        if (is_array($values['price'] ?? null)) {
            if ($this->customAmount) {
                // Customers set the amount of a custom amount voucher, so its own price stays at 0
                unset($values['price']);
            } else {
                $price = Localization::normalizeNumber($values['price']['value'] ?? null, $values['price']['locale'] ?? null);

                // Anything that isn't a number is left blank, for the `required` rule to report
                $values['price'] = is_numeric($price) ? (float)$price : null;
            }
        }

        parent::setAttributes($values, $safeOnly);
    }

    public function getIsAvailable(): bool
    {
        if (!$this->availableForPurchase) {
            return false;
        }

        return $this->getStatus() === static::STATUS_LIVE;
    }

    public function getStatus(): ?string
    {
        $status = parent::getStatus();

        if ($status === self::STATUS_ENABLED && $this->postDate) {
            $currentTime = DateTimeHelper::currentTimeStamp();
            $postDate = $this->postDate->getTimestamp();
            $expiryDate = $this->expiryDate ? $this->expiryDate->getTimestamp() : null;

            if ($postDate <= $currentTime && (!$expiryDate || $expiryDate > $currentTime)) {
                return self::STATUS_LIVE;
            }

            if ($postDate > $currentTime) {
                return self::STATUS_PENDING;
            }

            return self::STATUS_EXPIRED;
        }

        return $status;
    }

    public function getIsEditable(): bool
    {
        if ($this->getType()) {
            $uid = $this->getType()->uid;

            return Craft::$app->getUser()->checkPermission('giftVoucher-manageVoucherType:' . $uid);
        }

        return false;
    }

    public function getPdfUrl(LineItem $lineItem, mixed $option = null): string
    {
        return GiftVoucher::$plugin->getPdf()->getPdfUrl($lineItem->order, $lineItem, $option);
    }

    public function getCodes(LineItem $lineItem)
    {
        return Code::find()
            ->orderId($lineItem->order->id)
            ->lineItemId($lineItem->id)
            ->all();
    }

    /**
     * Returns what was entered as the price in the control panel, if it wasn't a number.
     */
    public function getInvalidPrice(): ?string
    {
        return $this->_invalidPrice;
    }

    public function setInvalidPrice(mixed $value): void
    {
        // Anything other than text can't be shown in the form again, but it's still invalid
        $this->_invalidPrice = $value === null || is_string($value) ? $value : '';
    }

    public function getProduct(): static
    {
        return $this;
    }

    public function getFieldLayout(): ?FieldLayout
    {
        $voucherType = $this->getType();

        return $voucherType ? $voucherType->getVoucherFieldLayout() : null;
    }

    public function getSupportedSites(): array
    {
        $voucherType = $this->getType();

        if (!$voucherType) {
            return parent::getSupportedSites();
        }

        // Only propagate to the sites the voucher type is enabled for
        return array_keys($voucherType->getSiteSettings());
    }

    public function getUriFormat(): ?string
    {
        $voucherTypeSiteSettings = $this->getType()->getSiteSettings();

        if (!isset($voucherTypeSiteSettings[$this->siteId])) {
            throw new InvalidConfigException('Voucher’s type (' . $this->getType()->id . ') is not enabled for site ' . $this->siteId);
        }

        return $voucherTypeSiteSettings[$this->siteId]->uriFormat;
    }

    public function getType()
    {
        // The type can change after Craft performs its initial permission check.
        if ($this->_voucherType && $this->_voucherType->id === $this->typeId) {
            return $this->_voucherType;
        }

        return $this->_voucherType = $this->typeId ? GiftVoucher::$plugin->getVoucherTypes()->getVoucherTypeById($this->typeId) : null;
    }


    // Implement Purchasable
    // =========================================================================

    public function getTaxCategory(): TaxCategory
    {
        if ($this->taxCategoryId) {
            if ($category = Commerce::getInstance()->getTaxCategories()->getTaxCategoryById($this->taxCategoryId)) {
                return $category;
            }
        }

        return Commerce::getInstance()->getTaxCategories()->getDefaultTaxCategory();
    }

    public function getShippingCategory(): ShippingCategory
    {
        if ($this->shippingCategoryId) {
            $shippingCategories = Commerce::getInstance()->getShippingCategories();

            if ($category = $shippingCategories->getShippingCategoryById($this->shippingCategoryId, $this->getStoreId())) {
                return $category;
            }

            // Vouchers save one category for every store, so other stores use their own category with the same handle.
            foreach (Commerce::getInstance()->getStores()->getAllStores() as $store) {
                $savedCategory = $shippingCategories->getShippingCategoryById($this->shippingCategoryId, $store->id);

                if ($savedCategory && ($category = $shippingCategories->getShippingCategoryByHandle($savedCategory->handle, $this->getStoreId()))) {
                    return $category;
                }
            }
        }

        return Commerce::getInstance()->getShippingCategories()->getDefaultShippingCategory($this->getStoreId());
    }

    /**
     * The shipping categories to choose from in a store, the voucher's own by default. A voucher saves one category for
     * every store, so the saved one can belong to another store. It's listed as well, otherwise the field would select
     * the first category it has, and saving the voucher for any reason would replace the one staff chose.
     */
    public function availableShippingCategories(?int $storeId = null): array
    {
        $shippingCategories = Commerce::getInstance()->getShippingCategories();
        $options = $shippingCategories->getAllShippingCategories($storeId ?? $this->getStoreId())->all();

        if (!$this->shippingCategoryId || in_array($this->shippingCategoryId, array_column($options, 'id'), false)) {
            return $options;
        }

        foreach (Commerce::getInstance()->getStores()->getAllStores() as $store) {
            if ($category = $shippingCategories->getShippingCategoryById($this->shippingCategoryId, $store->id)) {
                // Name its store, as stores often use the same category names
                $category = clone $category;
                $category->name = Craft::t('site', $category->name) . ' (' . Craft::t('site', $store->getName()) . ')';
                $options[] = $category;

                break;
            }
        }

        return $options;
    }

    /**
     * Fills in the SKU from the voucher type's format. Validation fills it in again, once Craft has settled the slug.
     */
    public function generateSku(): void
    {
        $format = $this->getType()?->skuFormat;

        if ($format) {
            $this->sku = $this->_generatedSku = GiftVoucher::$plugin->getTemplates()->renderSandboxedObjectTemplate($format, $this);
        }
    }

    /**
     * Leaves a generated SKU blank after a refused save, because its format can use a value that still has to be corrected.
     */
    public function resetGeneratedSku(): void
    {
        // If only the SKU is wrong, such as one that's taken, it stays beside its error
        if ($this->_hasGeneratedSku() && array_keys($this->getErrors()) !== ['sku']) {
            $this->sku = $this->_generatedSku = '';
            $this->clearErrors('sku');
        }
    }

    public function getExistingCodes(): array
    {
        if ($this->_existingCodes === null) {
            $this->_existingCodes = [];
            $userId = Craft::$app->getUser()->getId();

            if ($userId) {
                $this->_existingCodes = Code::find()->ownerId($userId)->all();
            }
        }

        return $this->_existingCodes;
    }

    public function beforeSave(bool $isNew): bool
    {
        // A copy can't be sold until staff give it a SKU of its own. Craft disables its other sites to match.
        if ($isNew && $this->duplicateOf && $this->sku === $this->duplicateOf->sku) {
            $this->enabled = false;
        }

        if ($this->enabled && !$this->postDate) {
            // Default the post date to the current date/time, in the site's time zone. Craft's time field shows a date's own hours, so a UTC date would come back wrong if this save is refused.
            $this->postDate = DateTimeHelper::now();
        }

        return parent::beforeSave($isNew);
    }

    public function afterSave(bool $isNew): void
    {
        // A saved SKU doesn't change unless someone changes it
        $this->_generatedSku = null;

        if (!$isNew) {
            $voucherRecord = VoucherRecord::findOne($this->id);

            if (!$voucherRecord) {
                throw new Exception('Invalid voucher id: ' . $this->id);
            }
        } else {
            $voucherRecord = new VoucherRecord();
            $voucherRecord->id = $this->id;
        }

        $voucherRecord->postDate = $this->postDate;
        $voucherRecord->expiryDate = $this->expiryDate;
        $voucherRecord->typeId = $this->typeId;
        $voucherRecord->promotable = $this->promotable;
        $voucherRecord->availableForPurchase = $this->availableForPurchase;
        $voucherRecord->taxCategoryId = $this->taxCategoryId;
        $voucherRecord->shippingCategoryId = $this->shippingCategoryId;
        $voucherRecord->price = $this->price;
        $voucherRecord->customAmount = $this->customAmount;

        // Generate SKU if empty
        if (empty($this->sku)) {
            try {
                $voucherType = GiftVoucher::$plugin->getVoucherTypes()->getVoucherTypeById($this->typeId);
                $this->sku = GiftVoucher::$plugin->getTemplates()->renderSandboxedObjectTemplate((string)$voucherType->skuFormat, $this);
            } catch (\Exception) {
                $this->sku = '';
            }
        }

        $sku = $this->sku;

        // Every site shares one SKU, which the first site's save has already stored
        if (!$this->propagating) {
            $voucherRecord->sku = $sku;
        }

        $voucherRecord->save(false);

        parent::afterSave($isNew);

        // Commerce has now given a copy a temporary SKU
        if ($this->duplicateOf && !$this->propagating) {
            if ($sku === $this->duplicateOf->sku) {
                // Store the same one here, or the next save would give Commerce the original's SKU and stop the original from being saved
                $voucherRecord->sku = $this->sku;
                $voucherRecord->save(false);
            } else {
                // Custom code gave the copy its own SKU, so keep that for the next save
                $this->sku = $sku;
            }
        }
    }

    public function afterRestore(): void
    {
        parent::afterRestore();

        // Commerce keeps a purchasable's own rows while it's in the trash, so there's nothing to save unless the SKU has been taken since
        $sku = $this->_getRestoredSku($this->sku);

        if ($sku === $this->sku) {
            return;
        }

        // Save a fresh copy, as this one was loaded from the trash
        $voucher = static::find()->id($this->id)->siteId($this->siteId)->status(null)->one();

        if (!$voucher) {
            return;
        }

        $this->sku = $voucher->sku = $sku;

        $voucher->resaving = true;
        $voucher->setScenario(self::SCENARIO_ESSENTIALS);

        if (!Craft::$app->getElements()->saveElement($voucher)) {
            GiftVoucher::error('Voucher ' . $this->id . ' was restored but couldn’t be saved again: ' . implode(' ', $voucher->getErrorSummary(true)));
        }
    }

    public function getPurchasableId(): ?int
    {
        return $this->id;
    }

    public function getSnapshot(): array
    {
        $data = [];

        $data['type'] = self::class;

        // Default Voucher custom field handles
        $voucherFields = [];
        $voucherFieldsEvent = new CustomizeVoucherSnapshotFieldsEvent([
            'voucher' => $this,
            'fields' => $voucherFields,
        ]);

        // Allow plugins to modify fields to be fetched
        if ($this->hasEventHandlers(self::EVENT_BEFORE_CAPTURE_VOUCHER_SNAPSHOT)) {
            $this->trigger(self::EVENT_BEFORE_CAPTURE_VOUCHER_SNAPSHOT, $voucherFieldsEvent);
        }

        $voucherAttributes = $this->attributes();

        // Remove custom fields
        if (($fieldLayout = $this->getFieldLayout()) !== null) {
            foreach ($fieldLayout->getCustomFields() as $field) {
                ArrayHelper::removeValue($voucherAttributes, $field->handle);
            }
        }

        // Add back the custom fields they want
        foreach ($voucherFieldsEvent->fields as $field) {
            $voucherAttributes[] = $field;
        }

        $variantData = $this->toArray($voucherAttributes, [], false);

        $voucherDataEvent = new CustomizeVoucherSnapshotDataEvent([
            'voucher' => $this,
            'fieldData' => $variantData,
        ]);

        // Allow plugins to modify captured Voucher data
        if ($this->hasEventHandlers(self::EVENT_AFTER_CAPTURE_VOUCHER_SNAPSHOT)) {
            $this->trigger(self::EVENT_AFTER_CAPTURE_VOUCHER_SNAPSHOT, $voucherDataEvent);
        }

        return array_merge($voucherDataEvent->fieldData, $data);
    }

    public function getPrice(): float
    {
        return (float)$this->price;
    }

    public function getSku(): string
    {
        return $this->sku;
    }

    public function getDescription(): string
    {
        $description = $this->title;

        if ($format = $this->getType()->descriptionFormat) {
            if ($rendered = GiftVoucher::$plugin->getTemplates()->renderSandboxedObjectTemplate($format, $this)) {
                $description = $rendered;
            }
        }

        // If title is not set yet default to blank string
        return (string)$description;
    }

    public function getTaxCategoryId(): int
    {
        return $this->taxCategoryId;
    }


    // Protected Methods
    // =========================================================================

    protected function defineRules(): array
    {
        $rules = parent::defineRules();

        // This comes first, so a price that isn't a number isn't reported as blank by the `required` rules
        array_unshift($rules, [['price'], function(string $attribute): void {
            if ($this->price === null && $this->_invalidPrice !== null) {
                $this->addError($attribute, Craft::t('gift-voucher', 'Enter a valid amount.'));
            }
        }, 'skipOnEmpty' => false]);

        // Craft's own rules fill in a blank slug, and change one that's taken. Commerce's SKU rules come after those, so fill in a generated SKU between them.
        $position = array_search(['sku'], array_column($rules, 0), true);
        array_splice($rules, (int)$position, 0, [[['sku'], function(): void {
            if ($this->_hasGeneratedSku()) {
                $this->generateSku();
            }
        }, 'skipOnEmpty' => false]]);

        $rules[] = [['typeId', 'sku', 'price'], 'required'];
        $rules[] = [['sku'], 'string'];
        $rules[] = [['postDate', 'expiryDate'], DateTimeValidator::class];

        // Commerce only checks for a taken SKU when a purchasable is enabled. A copy is disabled when it's given its first SKU, so check that one too.
        foreach ($rules as $rule) {
            if ($rule[0] === ['sku'] && isset($rule['targetClass'])) {
                $rules[] = array_merge($rule, [
                    'on' => self::SCENARIO_DEFAULT,
                    'when' => fn(): bool => $this->_isCopyWithoutSku(),
                ]);
            }
        }

        // A voucher enabled for another site only is saved in the default scenario
        $rules[] = [['sku'], function(string $attribute): void {
            if ($this->enabled && $this->getSkuAsText() === '' && $this->_isCopyWithoutSku()) {
                $this->addError($attribute, Craft::t('gift-voucher', 'Enter a SKU on the voucher’s edit page before enabling it.'));
            }
        }, 'on' => [self::SCENARIO_DEFAULT, self::SCENARIO_LIVE]];

        return $rules;
    }

    public function getShippingCategoryId(): int
    {
        return $this->shippingCategoryId;
    }

    public function hasFreeShipping(): bool
    {
        return true;
    }

    public function getIsPromotable(): bool
    {
        return $this->promotable;
    }

    public function getLineItemRules(LineItem $lineItem): array
    {
        $rules = parent::getLineItemRules($lineItem);

        // Codes for a completed order were generated at checkout, so its amounts can't be corrected here
        if (!$this->customAmount || $lineItem->getOrder()?->isCompleted) {
            return $rules;
        }

        $rules[] = ['options', function($attribute, $params, Validator $validator) use ($lineItem): void {
            $amount = $lineItem->getOptions()['amount'] ?? null;

            if (is_string($amount)) {
                $amount = trim($amount);
            }

            // `populateLineItem()` ignores an amount it can't read, which would sell the voucher at its own price, usually 0
            if ($amount && !is_numeric($amount)) {
                $validator->addError($lineItem, $attribute, Craft::t('gift-voucher', 'Enter the voucher amount as a number, such as 12.50.'));

                return;
            }

            $order = $lineItem->getOrder();

            // Staff may still have to complete an order the customer has paid for
            if ($order && ($order->getTotalPaid() > 0 || $order->getTotalAuthorized() > 0)) {
                return;
            }

            $price = $this->_getUpdatedLineItemPrice($lineItem);

            // Any other amount is allowed, as long as the voucher's own price or the site's code makes it worth something
            if ($price !== null && $price <= 0) {
                $validator->addError($lineItem, $attribute, Craft::t('gift-voucher', 'Enter a voucher amount of more than 0.'));
            }
        }, 'skipOnEmpty' => false];

        return $rules;
    }

    public function populateLineItem(LineItem $lineItem): void
    {
        if ($lineItem->purchasable === $this && $lineItem->purchasable->customAmount) {
            $options = $lineItem->options;

            // A zero or negative amount would lower the price of everything else in the cart
            if (isset($options['amount']) && is_numeric($options['amount']) && $options['amount'] > 0) {
                $lineItem->price = $options['amount'];

                // A promotional price is worked out from the voucher's own price, so it doesn't apply to another amount
                $lineItem->setPromotionalPrice(null);
            }
        }
    }

    protected function route(): array|string|null
    {
        if (!$this->previewing && $this->getStatus() !== self::STATUS_LIVE) {
            return null;
        }

        // Make sure the voucher type is set to have URLs for this site
        $siteId = Craft::$app->getSites()->currentSite->id;
        $voucherTypeSiteSettings = $this->getType()->getSiteSettings();

        if (!isset($voucherTypeSiteSettings[$siteId]) || !$voucherTypeSiteSettings[$siteId]->hasUrls) {
            return null;
        }

        return [
            'templates/render', [
                'template' => $voucherTypeSiteSettings[$siteId]->template,
                'variables' => [
                    'voucher' => $this,
                    'product' => $this,
                ],
            ],
        ];
    }

    protected function attributeHtml(string $attribute): string
    {
        $voucherType = $this->getType();

        switch ($attribute) {
            case 'type':
                {
                    return ($voucherType ? Html::encode(Craft::t('site', $voucherType->name)) : '');
                }
            case 'taxCategory':
                {
                    $taxCategory = $this->getTaxCategory();

                    return ($taxCategory ? Html::encode(Craft::t('site', $taxCategory->name)) : '');
                }
            case 'shippingCategory':
                {
                    $shippingCategory = $this->getShippingCategory();

                    return ($shippingCategory ? Html::encode(Craft::t('site', $shippingCategory->name)) : '');
                }
            case 'price':
            case 'priceView':
            case 'basePrice':
                {
                    // Cards use Commerce's `priceView` and `basePrice`, which vouchers don't have, so show the voucher's own price for each
                    $code = Commerce::getInstance()->getPaymentCurrencies()->getPrimaryPaymentCurrencyIso();

                    return Craft::$app->getLocale()->getFormatter()->asCurrency($this->price, strtoupper($code));
                }
            case 'availableForPurchase':
            case 'promotable':
                {
                    return ($this->$attribute ? '<span data-icon="check" title="' . Craft::t('gift-voucher', 'Yes') . '"></span>' : '');
                }
            default:
                {
                    return parent::attributeHtml($attribute);
                }
        }
    }

    protected function inlineAttributeInputHtml(string $attribute): string
    {
        // Commerce's Price input edits `basePrice`, which vouchers don't use
        if ($attribute === 'price') {
            if ($this->customAmount) {
                return $this->attributeHtml($attribute);
            }

            $currency = strtoupper(Commerce::getInstance()->getPaymentCurrencies()->getPrimaryPaymentCurrencyIso());

            return Currency::moneyInputHtml(Craft::$app->getFormattingLocale()->getFormatter()->asDecimal($this->price ?? 0), [
                'id' => 'price',
                'name' => 'price',
                'currency' => $currency,
                'currencyLabel' => $currency,
            ]);
        }

        return parent::inlineAttributeInputHtml($attribute);
    }

    protected function cpEditUrl(): ?string
    {
        $voucherType = $this->getType();

        if ($voucherType) {
            return UrlHelper::cpUrl('gift-voucher/vouchers/' . $voucherType->handle . '/' . $this->id);
        }

        return null;
    }


    // Private Methods
    // =========================================================================

    /**
     * Whether the SKU came from the voucher type's format and hasn't been saved or changed since.
     */
    private function _hasGeneratedSku(): bool
    {
        return $this->_generatedSku !== null && $this->sku === $this->_generatedSku;
    }

    /**
     * Whether the saved voucher is a copy that hasn't been given a SKU, which is disabled and has Commerce's temporary one.
     * Vouchers could go on sale with a temporary SKU before copies were disabled, and those have to keep saving.
     */
    private function _isCopyWithoutSku(): bool
    {
        if (!$this->id) {
            return false;
        }

        $sku = (new Query())
            ->select(['vouchers.sku'])
            ->from(['vouchers' => '{{%giftvoucher_vouchers}}'])
            ->innerJoin(['elements' => '{{%elements}}'], '[[elements.id]] = [[vouchers.id]]')
            ->where(['vouchers.id' => $this->id, 'elements.enabled' => false])
            ->scalar();

        return $sku && \craft\commerce\helpers\Purchasable::isTempSku($sku);
    }

    /**
     * Commerce validates a cart before it updates the prices in it, so a line item can still have the price from before its amount was changed.
     * Returns the price it's about to get, or null if only the site's own code knows it.
     */
    private function _getUpdatedLineItemPrice(LineItem $lineItem): ?float
    {
        $order = $lineItem->getOrder();

        // Prices aren't updated in the other modes, such as when a site sets its own
        if ($order?->getRecalculationMode() !== Order::RECALCULATION_MODE_ALL) {
            return $lineItem->getPrice();
        }

        // A site can set prices in these events, which only run while Commerce recalculates the order
        if ($order->hasEventHandlers(Order::EVENT_BEFORE_LINE_ITEMS_REFRESHED) || $order->hasEventHandlers(Order::EVENT_AFTER_LINE_ITEMS_REFRESHED)) {
            return null;
        }

        // Use a copy, so the cart isn't changed
        $copy = clone $lineItem;
        $copy->refresh();

        return $copy->getPrice();
    }

    /**
     * Another purchasable can take a voucher's SKU while the voucher is in the trash. Add a number to the restored one, as Commerce does for variants.
     */
    private function _getRestoredSku(string $sku): string
    {
        $isTaken = fn(string $sku): bool => (new Query())
            ->from(['purchasables' => '{{%commerce_purchasables}}'])
            ->innerJoin(['elements' => '{{%elements}}'], '[[elements.id]] = [[purchasables.id]]')
            ->where([
                'elements.dateDeleted' => null,
                'elements.draftId' => null,
                'elements.revisionId' => null,
            ])
            ->andWhere(['not', ['purchasables.id' => $this->id]])
            ->andWhere(Db::parseParam('purchasables.sku', Db::escapeParam($sku), '=', true))
            ->exists();

        $restoredSku = $sku;

        for ($i = 1; $isTaken($restoredSku); $i++) {
            $restoredSku = $sku . '-' . $i;
        }

        return $restoredSku;
    }
}
