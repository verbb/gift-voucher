<?php
namespace verbb\giftvoucher\models;

use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\records\VoucherType as VoucherTypeRecord;

use Craft;
use craft\base\Model;
use craft\behaviors\FieldLayoutBehavior;
use craft\helpers\ArrayHelper;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\models\FieldLayout;
use craft\validators\HandleValidator;
use craft\validators\UniqueValidator;

class VoucherType extends Model
{
    // Properties
    // =========================================================================

    public ?int $id = null;
    public ?string $name = null;
    public ?string $handle = null;
    public ?string $skuFormat = null;
    public ?string $descriptionFormat = '{title}';
    public ?string $template = null;
    public ?int $fieldLayoutId = null;
    public ?string $uid = null;

    private ?array $_siteSettings = null;


    // Public Methods
    // =========================================================================

    public function __toString(): string
    {
        return (string)$this->handle;
    }

    public function getCpEditUrl(): ?string
    {
        // Match VoucherTypesController, which only lets admins in, and only while admin changes are allowed.
        if (!$this->id || !Craft::$app->getUser()->getIsAdmin() || !Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            return null;
        }

        return UrlHelper::cpUrl('gift-voucher/voucher-types/' . $this->id);
    }

    public function getSiteSettings(): array
    {
        if ($this->_siteSettings !== null) {
            return $this->_siteSettings;
        }

        if (!$this->id) {
            return [];
        }

        $this->setSiteSettings(ArrayHelper::index(GiftVoucher::$plugin->getVoucherTypes()->getVoucherTypeSites($this->id), 'siteId'));

        return $this->_siteSettings;
    }

    public function setSiteSettings(array $siteSettings): void
    {
        $this->_siteSettings = $siteSettings;

        foreach ($this->_siteSettings as $settings) {
            $settings->setVoucherType($this);
        }
    }

    public function getVoucherFieldLayout(): FieldLayout
    {
        return $this->getBehavior('voucherFieldLayout')->getFieldLayout();
    }

    public function getConfig(): array
    {
        $config = [
            'name' => $this->name,
            'handle' => $this->handle,
            'skuFormat' => $this->skuFormat,
            'descriptionFormat' => $this->descriptionFormat,
            'siteSettings' => [],
        ];

        $generateLayoutConfig = function(FieldLayout $fieldLayout): array {
            $fieldLayoutConfig = $fieldLayout->getConfig();

            if ($fieldLayoutConfig) {
                if (empty($fieldLayout->id)) {
                    $layoutUid = StringHelper::UUID();
                    $fieldLayout->uid = $layoutUid;
                } else {
                    $layoutUid = Db::uidById('{{%fieldlayouts}}', $fieldLayout->id);
                }

                return [$layoutUid => $fieldLayoutConfig];
            }

            return [];
        };

        $config['voucherFieldLayouts'] = $generateLayoutConfig($this->getFieldLayout());

        // Get the site settings
        $allSiteSettings = $this->getSiteSettings();

        foreach ($allSiteSettings as $siteId => $settings) {
            $siteUid = Db::uidById('{{%sites}}', $siteId);
            $config['siteSettings'][$siteUid] = [
                'hasUrls' => $settings['hasUrls'],
                'uriFormat' => $settings['uriFormat'],
                'template' => $settings['template'],
            ];
        }

        return $config;
    }

    public function validateFieldLayout(): void
    {
        $fieldLayout = $this->getFieldLayout();

        // Before 5.8, Craft only looks for matching handles when some are reserved. It never lets a field use this one.
        $fieldLayout->reservedFieldHandles = ['id'];

        if (!$fieldLayout->validate()) {
            $this->addModelErrors($fieldLayout, 'fieldLayout');
        }
    }


    // Public Methods
    // =========================================================================

    protected function defineRules(): array
    {
        return [
            [['id', 'fieldLayoutId'], 'number', 'integerOnly' => true],
            [['name', 'handle'], 'required'],
            [['name', 'handle', 'descriptionFormat'], 'string', 'max' => 255],
            [['handle'], UniqueValidator::class, 'targetClass' => VoucherTypeRecord::class, 'targetAttribute' => ['handle'], 'message' => 'Not Unique'],
            [['handle'], HandleValidator::class, 'reservedWords' => ['id', 'dateCreated', 'dateUpdated', 'uid', 'title']],
            [['fieldLayout'], 'validateFieldLayout'],
        ];
    }

    protected function defineBehaviors(): array
    {
        $behaviors = parent::defineBehaviors();

        $behaviors['voucherFieldLayout'] = [
            'class' => FieldLayoutBehavior::class,
            'elementType' => Voucher::class,
            'idAttribute' => 'fieldLayoutId',
        ];

        return $behaviors;
    }
}
