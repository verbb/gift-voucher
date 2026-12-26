<?php
namespace craft\base {
    interface ElementInterface
    {
    }
}

namespace craft\fields {
    use craft\base\ElementInterface;

    class BaseRelationField
    {
        public ?string $handle = null;

        public function normalizeValue(mixed $value, ?ElementInterface $element): mixed
        {
            return ['source' => 'value', 'value' => $value];
        }

        public function normalizeValueFromRequest(mixed $value, ?ElementInterface $element): mixed
        {
            return ['source' => 'request', 'value' => $value];
        }

        protected function inputHtml(mixed $value, ?ElementInterface $element, bool $inline): string
        {
            return '';
        }
    }
}

namespace craft\commerce\elements {
    use craft\base\ElementInterface;

    class Order implements ElementInterface
    {
        public ?int $id = 7;
        public bool $isCompleted = false;

        public function __construct(private mixed $fieldValue = null)
        {
        }

        public function getFieldValue(string $fieldHandle): mixed
        {
            return $this->fieldValue;
        }
    }
}

namespace craft\commerce\db {
    class Table
    {
        public const ORDERS = '{{%commerce_orders}}';
    }
}

namespace craft\db {
    // Only answers whether an order is saved as completed.
    class Query
    {
        public static array $completedIds = [];
        private array $where = [];

        public function from(string $table): self
        {
            return $this;
        }

        public function where(array $where): self
        {
            $this->where = $where;

            return $this;
        }

        public function exists(): bool
        {
            return ($this->where['isCompleted'] ?? null) === true && in_array($this->where['id'], self::$completedIds, true);
        }
    }
}

namespace verbb\giftvoucher\elements {
    class Code
    {
    }
}

namespace verbb\giftvoucher\storage {
    class Order
    {
        public ?string $fieldHandle = null;
    }

    class Session
    {
    }
}

namespace verbb\giftvoucher {
    class GiftVoucher
    {
        public static mixed $plugin = null;
    }
}

namespace {
    class Craft
    {
        public static mixed $app = null;

        public static function t(string $category, string $message): string
        {
            return $message;
        }
    }

    require __DIR__ . '/../../src/fields/Codes.php';

    use craft\base\ElementInterface;
    use craft\commerce\elements\Order as CommerceOrder;
    use craft\db\Query;
    use verbb\giftvoucher\fields\Codes;
    use verbb\giftvoucher\GiftVoucher;
    use verbb\giftvoucher\storage\Order as OrderStorage;
    use verbb\giftvoucher\storage\Session;

    class FixtureElement implements ElementInterface
    {
    }

    class FixturePlugin
    {
        public function __construct(private mixed $storage)
        {
        }

        public function getCodeStorage(): mixed
        {
            return $this->storage;
        }
    }

    // The codes stored on an order.
    class FixtureCodeQuery
    {
        public function __construct(private array $ids)
        {
        }

        public function status(mixed $value): self
        {
            return $this;
        }

        public function limit(mixed $value): self
        {
            return $this;
        }

        public function ids(): array
        {
            return $this->ids;
        }
    }

    class FixtureApp
    {
        public bool $isCpRequest = false;
        public array $permissions = [];

        public function getRequest(): self
        {
            return $this;
        }

        public function getUser(): self
        {
            return $this;
        }

        public function getIsCpRequest(): bool
        {
            return $this->isCpRequest;
        }

        public function checkPermission(string $permission): bool
        {
            return in_array($permission, $this->permissions, true);
        }
    }

    function check(string $label, bool $condition): void
    {
        if (!$condition) {
            throw new RuntimeException("Failed: {$label}");
        }

        echo "{$label}: PASS\n";
    }

    // A storefront request from a guest, until a check below changes it.
    Craft::$app = new FixtureApp();
    $field = new Codes();
    $field->handle = 'giftVoucherCodes';
    $storedCodes = ['persisted-code-relation'];
    $order = new CommerceOrder($storedCodes);
    $submittedIds = [101, 202];

    $orderStorage = new OrderStorage();
    $orderStorage->fieldHandle = 'giftVoucherCodes';
    GiftVoucher::$plugin = new FixturePlugin($orderStorage);

    check(
        'Posted IDs cannot replace the configured Order storage relationship',
        $field->normalizeValueFromRequest($submittedIds, $order) === $storedCodes
    );

    check(
        'Alternate posted field representations cannot replace the configured relationship',
        $field->normalizeValueFromRequest('101', $order) === $storedCodes
    );

    check(
        'Programmatic Order storage writes retain the standard normalization path',
        $field->normalizeValue($submittedIds, $order) === ['source' => 'value', 'value' => $submittedIds]
    );

    $staffPermissions = ['commerce-editOrders', 'giftVoucher-manageCodes'];
    $posted = ['source' => 'request', 'value' => $submittedIds];

    Craft::$app->permissions = $staffPermissions;
    check(
        'Storefront requests are ignored from someone with every permission',
        $field->normalizeValueFromRequest($submittedIds, $order) === $storedCodes
    );

    Craft::$app->isCpRequest = true;

    foreach ($staffPermissions as $permission) {
        Craft::$app->permissions = [$permission];
        check(
            "Control panel requests are ignored from staff who only have {$permission}",
            $field->normalizeValueFromRequest($submittedIds, $order) === $storedCodes
        );
    }

    Craft::$app->permissions = $staffPermissions;
    check(
        'Staff who can edit orders and manage codes can change a cart’s codes',
        $field->normalizeValueFromRequest($submittedIds, $order) === $posted
    );

    // The order page posts a blank value, then the codes the page was opened with. PHP keeps those as an array.
    parse_str('codes=&codes[savedCodeIds]=1,2', $page);
    check(
        'Staff can remove every code from a cart',
        $field->normalizeValueFromRequest($page['codes'], new CommerceOrder(new FixtureCodeQuery([1, 2]))) === ['source' => 'request', 'value' => []]
    );

    foreach (['A blank value' => '', 'A code query' => new FixtureCodeQuery([1])] as $label => $value) {
        check("{$label} is left to Craft", $field->normalizeValueFromRequest($value, $order) === ['source' => 'request', 'value' => $value]);
    }

    // The page posts the codes the order had when it was opened, which can have changed since. The IDs are the codes the
    // page was opened with, the stored ones, the posted ones and the expected result.
    foreach ([
        'Nothing changed since: the posted codes are used, in their new order' => [[1, 2], [1, 2], [2, 1], [2, 1]],
        'Removed elsewhere: an untouched field doesn’t bring the code back' => [[1], [], [1], []],
        'Added elsewhere: an untouched field doesn’t remove the code' => [[1], [1, 2], [1], [1, 2]],
        'Removed elsewhere: a code added in the field is still added' => [[1], [], [1, 3], [3]],
        'Added elsewhere: a code removed in the field is still removed' => [[1], [1, 2], [], [2]],
        'Added elsewhere and in the field: the code is only added once' => [[], [2], [2], [2]],
    ] as $label => [$openedIds, $storedIds, $postedIds, $expectedIds]) {
        check($label, $field->normalizeValueFromRequest(
            [...array_map('strval', $postedIds), 'savedCodeIds' => implode(',', $openedIds)],
            new CommerceOrder(new FixtureCodeQuery($storedIds)),
        ) === ['source' => 'request', 'value' => $expectedIds]);
    }

    // Commerce can apply the posted order before or after it sets the fields, so what's saved decides.
    $order->isCompleted = true;
    check(
        'Staff can change the codes while marking a cart as completed',
        $field->normalizeValueFromRequest($submittedIds, $order) === $posted
    );

    Query::$completedIds = [$order->id];

    foreach (['as completed' => true, 'as a cart, from a page opened before it completed' => false] as $label => $isCompleted) {
        $order->isCompleted = $isCompleted;
        check(
            "A completed order keeps its codes when posted {$label}",
            $field->normalizeValueFromRequest($submittedIds, $order) === $storedCodes &&
                $field->normalizeValueFromRequest('', $order) === $storedCodes
        );
    }

    Query::$completedIds = [];
    Craft::$app = new FixtureApp();

    $orderStorage->fieldHandle = 'otherVoucherCodes';
    check(
        'Unconfigured Gift Voucher Code fields retain request population',
        $field->normalizeValueFromRequest($submittedIds, $order) === ['source' => 'request', 'value' => $submittedIds]
    );

    GiftVoucher::$plugin = new FixturePlugin(new Session());
    check(
        'Session storage does not change Gift Voucher Code field behavior',
        $field->normalizeValueFromRequest($submittedIds, $order) === ['source' => 'request', 'value' => $submittedIds]
    );

    $orderStorage->fieldHandle = 'giftVoucherCodes';
    GiftVoucher::$plugin = new FixturePlugin($orderStorage);
    check(
        'Non-order elements retain Gift Voucher Code field behavior',
        $field->normalizeValueFromRequest($submittedIds, new FixtureElement()) === ['source' => 'request', 'value' => $submittedIds]
    );
}
