<?php
namespace verbb\giftvoucher\elements\db;

use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\models\VoucherType;

use Craft;
use craft\db\Query;
use craft\db\QueryAbortedException;
use craft\elements\db\ElementQuery;
use craft\helpers\Db;

use DateTime;

class VoucherQuery extends ElementQuery
{
    // Properties
    // =========================================================================

    public bool $editable = false;
    public mixed $price = null;
    public mixed $sku = null;
    public mixed $typeId = null;
    public mixed $postDate = null;
    public mixed $before = null;
    public mixed $after = null;
    public mixed $expiryDate = null;
    public mixed $promotable = null;
    public mixed $availableForPurchase = null;


    // Public Methods
    // =========================================================================

    public function __construct(string $elementType, array $config = [])
    {
        // Default status
        if (!isset($config['status'])) {
            $config['status'] = Voucher::STATUS_LIVE;
        }

        parent::__construct($elementType, $config);
    }

    public function __set($name, $value)
    {
        switch ($name) {
            case 'type':
                $this->type($value);

                break;
            default:
                parent::__set($name, $value);
        }
    }

    public function type($value): static
    {
        if ($value instanceof VoucherType) {
            $this->typeId = $value->id;
        } elseif ($value !== null) {
            $this->typeId = (new Query())
                ->select(['id'])
                ->from(['{{%giftvoucher_vouchertypes}}'])
                ->where(Db::parseParam('handle', $value))
                ->column();
        } else {
            $this->typeId = null;
        }

        return $this;
    }

    public function typeId($value): static
    {
        $this->typeId = $value;

        return $this;
    }

    public function price($value): static
    {
        $this->price = $value;

        return $this;
    }

    public function sku($value): static
    {
        $this->sku = $value;

        return $this;
    }

    public function before(mixed $value): static
    {
        $this->before = $value;

        return $this;
    }

    public function after(mixed $value): static
    {
        $this->after = $value;

        return $this;
    }

    public function editable(bool $value = true): static
    {
        $this->editable = $value;

        return $this;
    }

    public function postDate($value): static
    {
        $this->postDate = $value;

        return $this;
    }

    public function expiryDate($value): static
    {
        $this->expiryDate = $value;

        return $this;
    }

    public function promotable(bool|string|null $value = true): static
    {
        $this->promotable = $value === null || $value === '' ? null : (bool)$value;

        return $this;
    }

    public function availableForPurchase(bool|string|null $value = true): static
    {
        $this->availableForPurchase = $value === null || $value === '' ? null : (bool)$value;

        return $this;
    }


    // Protected Methods
    // =========================================================================

    protected function beforePrepare(): bool
    {
        // See if 'type' were set to invalid handles
        if ($this->typeId === []) {
            return false;
        }

        $this->joinElementTable('giftvoucher_vouchers');

        $this->query->select([
            'giftvoucher_vouchers.id',
            'giftvoucher_vouchers.typeId',
            'giftvoucher_vouchers.taxCategoryId',
            'giftvoucher_vouchers.shippingCategoryId',
            'giftvoucher_vouchers.postDate',
            'giftvoucher_vouchers.expiryDate',
            'giftvoucher_vouchers.sku',
            'giftvoucher_vouchers.price',
            'giftvoucher_vouchers.customAmount',
            'giftvoucher_vouchers.promotable',
            'giftvoucher_vouchers.availableForPurchase',
        ]);

        foreach (['promotable', 'availableForPurchase'] as $param) {
            $value = $this->$param;

            // `false` is a filter too. Only a blank value isn't, such as one from a search form with nothing chosen.
            if (!in_array($value, [null, '', []], true)) {
                $column = "giftvoucher_vouchers.$param";

                if (is_array($value)) {
                    $this->subQuery->andWhere([$column => $value]);
                } else {
                    // Criteria can be text, such as `true` or `not 1`
                    $value = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $value;
                    $this->subQuery->andWhere(Db::parseBooleanParam($column, $value));
                }
            }
        }

        if ($this->postDate) {
            $this->subQuery->andWhere(Db::parseDateParam('giftvoucher_vouchers.postDate', $this->postDate));
        }

        // Each of these narrows the results, so a range returns only the vouchers posted within it.
        if ($this->before) {
            $this->subQuery->andWhere(Db::parseDateParam('giftvoucher_vouchers.postDate', $this->before, '<'));
        }

        if ($this->after) {
            $this->subQuery->andWhere(Db::parseDateParam('giftvoucher_vouchers.postDate', $this->after, '>='));
        }

        if ($this->expiryDate) {
            $this->subQuery->andWhere(Db::parseDateParam('giftvoucher_vouchers.expiryDate', $this->expiryDate));
        }

        if ($this->typeId) {
            $this->subQuery->andWhere(Db::parseParam('giftvoucher_vouchers.typeId', $this->typeId));
        }

        // 0 is a price, unlike a blank value
        if ($this->price || is_numeric($this->price)) {
            $this->subQuery->andWhere(Db::parseParam('giftvoucher_vouchers.price', $this->price));
        }

        if ($this->sku) {
            $this->subQuery->andWhere(Db::parseParam('giftvoucher_vouchers.sku', $this->sku));
        }

        $this->_applyEditableParam();

        return parent::beforePrepare();
    }

    protected function statusCondition(string $status): mixed
    {
        $currentTimeDb = Db::prepareDateForDb(new DateTime());

        return match ($status) {
            Voucher::STATUS_LIVE => [
                'and',
                [
                    'elements.enabled' => true,
                    'elements_sites.enabled' => true,
                ],
                ['<=', 'giftvoucher_vouchers.postDate', $currentTimeDb],
                [
                    'or',
                    ['giftvoucher_vouchers.expiryDate' => null],
                    ['>', 'giftvoucher_vouchers.expiryDate', $currentTimeDb],
                ],
            ],
            Voucher::STATUS_PENDING => [
                'and',
                [
                    'elements.enabled' => true,
                    'elements_sites.enabled' => true,
                ],
                ['>', 'giftvoucher_vouchers.postDate', $currentTimeDb],
            ],
            Voucher::STATUS_EXPIRED => [
                'and',
                [
                    'elements.enabled' => true,
                    'elements_sites.enabled' => true,
                ],
                ['not', ['giftvoucher_vouchers.expiryDate' => null]],
                ['<=', 'giftvoucher_vouchers.expiryDate', $currentTimeDb],
            ],
            default => parent::statusCondition($status),
        };
    }

    // Private Methods
    // =========================================================================

    private function _applyEditableParam(): void
    {
        if (!$this->editable) {
            return;
        }

        $user = Craft::$app->getUser()->getIdentity();

        if (!$user) {
            throw new QueryAbortedException();
        }

        // Limit the query to only the sections the user has permission to edit
        $this->subQuery->andWhere([
            'giftvoucher_vouchers.typeId' => GiftVoucher::$plugin->getVoucherTypes()->getEditableVoucherTypeIds(),
        ]);
    }
}
