<?php
namespace verbb\giftvoucher;

use verbb\giftvoucher\adjusters\GiftVoucherAdjuster;
use verbb\giftvoucher\adjusters\GiftVoucherLimitAdjuster;
use verbb\giftvoucher\web\assets\cp\GiftVoucherAsset;
use verbb\giftvoucher\base\PluginTrait;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\fields\Codes;
use verbb\giftvoucher\fields\Vouchers;
use verbb\giftvoucher\helpers\ProjectConfigData;
use verbb\giftvoucher\models\Settings;
use verbb\giftvoucher\services\Codes as CodesService;
use verbb\giftvoucher\services\VoucherTypes;
use verbb\giftvoucher\variables\GiftVoucherVariable;

use Craft;
use craft\enums\CmsEdition;
use craft\base\Model;
use craft\base\Plugin;
use craft\console\Application as ConsoleApplication;
use craft\console\Controller as ConsoleController;
use craft\console\controllers\ResaveController;
use craft\controllers\AppController;
use craft\controllers\ElementIndexesController;
use craft\controllers\ElementSearchController;
use craft\controllers\ElementSelectorModalsController;
use craft\controllers\LivePreviewController;
use craft\controllers\RelationalFieldsController;
use craft\events\DefineConsoleActionsEvent;
use craft\events\DefineFieldLayoutFieldsEvent;
use craft\events\DefineFieldsEvent;
use craft\events\PluginEvent;
use craft\events\RebuildConfigEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\fieldlayoutelements\TitleField;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\models\FieldLayout;
use craft\services\Elements;
use craft\services\Fields;
use craft\services\Plugins;
use craft\services\ProjectConfig;
use craft\services\Sites;
use craft\services\UserPermissions;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use craft\web\View;

use craft\commerce\adjusters\Tax;
use craft\commerce\controllers\CartController;
use craft\commerce\elements\Order;
use craft\commerce\events\ProcessPaymentEvent;
use craft\commerce\events\TransactionEvent;
use craft\commerce\models\LineItem;
use craft\commerce\models\OrderAdjustment;
use craft\commerce\services\Emails;
use craft\commerce\services\OrderAdjustments;
use craft\commerce\services\Payments;
use craft\commerce\services\Purchasables;
use craft\commerce\services\Stores;
use craft\commerce\services\Transactions;

use yii\base\ActionEvent;
use yii\base\Component;
use yii\base\Event;
use yii\queue\Queue;

use fostercommerce\klaviyoconnect\services\Track;
use fostercommerce\klaviyoconnect\models\EventProperties;
use verbb\giftvoucher\web\twig\CpExtensions;

class GiftVoucher extends Plugin
{
    // Constants
    // =========================================================================

    // Installs from before the setup checklist was added never see it, so updating sites keep their Vouchers index.
    public const SETUP_CHECKLIST_SINCE = '2026-11-23';


    // Properties
    // =========================================================================

    public bool $hasCpSection = true;
    public bool $hasCpSettings = true;
    public string $schemaVersion = '3.1.2';
    public string $minVersionRequired = '2.4.1';


    // Traits
    // =========================================================================

    use PluginTrait;


    // Public Methods
    // =========================================================================

    public function init(): void
    {
        parent::init();

        self::$plugin = $this;

        $this->_registerElementTypes();
        $this->_registerFieldTypes();
        $this->_registerPurchasableTypes();
        $this->_registerVariable();
        $this->_registerEventHandlers();
        $this->_registerAdjusters();
        $this->_registerProjectConfigEventHandlers();

        if (Craft::$app->getRequest()->getIsCpRequest()) {
            $this->_registerCpRoutes();
            $this->_registerCpTwigExtensions();
            $this->_registerFieldLayoutListener();
            $this->_registerCodePermissions();
        }

        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            $this->_registerResaveCommand();
        }

        if (Craft::$app->edition !== CmsEdition::Solo) {
            $this->_registerPermissions();
        }

        // Setup dynamics component for code storage, because it can't be done in `static::config()`.
        // Only register this one component, as re-setting all components would discard the service instances
        // that the event and project config handlers above are already bound to.
        $this->set('codeStorage', $this->getSettings()->codeStorage);
    }

    public function afterInstall(): void
    {
        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            return;
        }

        Craft::$app->controller->redirect(UrlHelper::cpUrl('gift-voucher/vouchers'))->send();
    }

    public function getSettingsUrl(): bool
    {
        return false;
    }

    public function getSettingsResponse(): mixed
    {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('gift-voucher/settings'));
    }

    public function getCpNavItem(): ?array
    {
        $nav = parent::getCpNavItem();

        if (Craft::$app->getUser()->checkPermission('giftVoucher-manageVouchers')) {
            $nav['subnav']['vouchers'] = [
                'label' => Craft::t('gift-voucher', 'Vouchers'),
                'url' => 'gift-voucher/vouchers',
            ];
        }

        if (Craft::$app->getUser()->getIsAdmin()) {
            $nav['subnav']['voucherTypes'] = [
                'label' => Craft::t('gift-voucher', 'Voucher Types'),
                'url' => 'gift-voucher/voucher-types',
            ];
        }

        if (Craft::$app->getUser()->checkPermission('giftVoucher-manageCodes')) {
            $nav['subnav']['codes'] = [
                'label' => Craft::t('gift-voucher', 'Voucher Codes'),
                'url' => 'gift-voucher/codes',
            ];
        }

        if (
            Craft::$app->getUser()->checkPermission('giftVoucher-manageCodes') &&
            Craft::$app->getUser()->checkPermission('giftVoucher-bulkGenerateCodes')
        ) {
            $nav['subnav']['bulk-generate'] = [
                'label' => Craft::t('gift-voucher', 'Bulk Generate Codes'),
                'url' => 'gift-voucher/codes/bulk-generate',
            ];
        }

        if (Craft::$app->getUser()->getIsAdmin() && Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            $nav['subnav']['settings'] = [
                'label' => Craft::t('gift-voucher', 'Settings'),
                'url' => 'gift-voucher/settings',
            ];
        }

        return $nav;
    }

    public function beforeSaveSettings(): bool
    {
        if (!parent::beforeSaveSettings()) {
            return false;
        }

        // The settings page saves the code field layout along with the settings, so refuse both when it's invalid.
        return !Craft::$app->getRequest()->getIsCpRequest() || $this->getCodes()->validateFieldLayout();
    }


    // Protected Methods
    // =========================================================================

    protected function createSettingsModel(): Settings
    {
        return new Settings();
    }


    // Private Methods
    // =========================================================================

    private function _registerEventHandlers(): void
    {
        Event::on(Sites::class, Sites::EVENT_AFTER_SAVE_SITE, [$this->getVoucherTypes(), 'afterSaveSiteHandler']);
        Event::on(Sites::class, Sites::EVENT_AFTER_SAVE_SITE, [$this->getVouchers(), 'afterSaveSiteHandler']);
        Event::on(Stores::class, Stores::EVENT_BEFORE_APPLY_STORE_DELETE, [$this->getVouchers(), 'handleBeforeApplyStoreDelete']);
        Event::on(Order::class, Order::EVENT_BEFORE_VALIDATE, [$this->getCodeMasking(), 'handleBeforeValidateOrder']);
        Event::on(Order::class, Order::EVENT_BEFORE_VALIDATE, [$this->getCodes(), 'handleValidateOrder']);

        Event::on(LivePreviewController::class, LivePreviewController::EVENT_AFTER_ACTION, [$this->getVouchers(), 'handleAfterLivePreviewAction']);

        // Looked up when the event fires, because `init()` sets the plugin's components again after this.
        Event::on(OrderAdjustment::class, OrderAdjustment::EVENT_DEFINE_FIELDS, function(DefineFieldsEvent $event): void {
            $this->getCodeMasking()->handleDefineAdjustmentFields($event);
        });

        Event::on(CartController::class, CartController::EVENT_BEFORE_ACTION, [$this->getCodes(), 'handleBeforeCartAction']);
        Event::on(Order::class, Order::EVENT_BEFORE_COMPLETE_ORDER, [$this->getReservations(), 'handleBeforeCompleteOrder']);
        Event::on(Order::class, Order::EVENT_BEFORE_COMPLETE_ORDER, [$this->getCodes(), 'handleBeforeCompleteOrder']);
        Event::on(Order::class, Order::EVENT_AFTER_COMPLETE_ORDER, [$this->getCodes(), 'handleCompletedOrder']);
        Event::on(Order::class, Order::EVENT_BEFORE_SAVE, [$this->getReservations(), 'handleBeforeSaveOrder']);
        Event::on(Order::class, Order::EVENT_AFTER_SAVE, [$this->getReservations(), 'handleAfterSaveOrder']);
        Event::on(Payments::class, Payments::EVENT_BEFORE_PROCESS_PAYMENT, [$this->getCodes(), 'handleBeforeProcessPayment']);

        // Another plugin or module can refuse the payment from this event, in which case no value should be held. Listeners
        // on a parent class run after every listener on `Payments` itself, whichever order they were added in.
        Event::on(Component::class, Payments::EVENT_BEFORE_PROCESS_PAYMENT, function(Event $event): void {
            if ($event instanceof ProcessPaymentEvent) {
                $this->getReservations()->handleBeforeProcessPayment($event);
            }
        });

        Event::on(Payments::class, Payments::EVENT_AFTER_PROCESS_PAYMENT, [$this->getReservations(), 'handleAfterProcessPayment']);
        Event::on(Transactions::class, Transactions::EVENT_AFTER_SAVE_TRANSACTION, [$this->getReservations(), 'handleAfterSaveTransaction']);

        // Commerce contacts the gateway straight after this event. Another plugin or module can still stop the payment here, so
        // listen on a parent class, which runs after every listener on `Transactions` itself.
        Event::on(Component::class, Transactions::EVENT_AFTER_CREATE_TRANSACTION, function(Event $event): void {
            if ($event instanceof TransactionEvent) {
                $this->getReservations()->handleAfterCreateTransaction($event);
                $this->getReservations()->handleBeforeContactGateway($event);
            }
        });

        // Validate LineItems in case there are required fields in the Voucher Code that is generated by this LineItem
        Event::on(LineItem::class, LineItem::EVENT_BEFORE_VALIDATE, [$this->getCodes(), 'handleValidateLineItem']);

        // Wait for an order's codes before sending its emails
        Event::on(Queue::class, Queue::EVENT_BEFORE_EXEC, [$this->getCodes(), 'handleBeforeQueueJob']);

        // Potentially add the PDF to an email
        Event::on(Emails::class, Emails::EVENT_BEFORE_SEND_MAIL, [$this->getVouchers(), 'onBeforeSendEmail']);
        Event::on(Emails::class, Emails::EVENT_AFTER_SEND_MAIL, [$this->getVouchers(), 'onAfterSendEmail']);

        Event::on(View::class, View::EVENT_END_BODY, function($event) {
            $request = Craft::$app->getRequest();

            // Check if on the order overview screen, or editing an order. Segments exclude the `cpTrigger`
            // and any control panel base path, so this matches however the control panel URL is set up.
            if ($request->isCpRequest && $request->getSegment(1) === 'commerce' && $request->getSegment(2) === 'orders') {
                $event->sender->registerAssetBundle(GiftVoucherAsset::class);

                $routeParams = Craft::$app->getUrlManager()->getRouteParams();
                $orderId = $routeParams['orderId'] ?? '';

                if ($orderId) {
                    $order = Order::find()->id($orderId)->one();
                    $user = Craft::$app->getUser()->getIdentity();

                    if ($order && $user && $this->getOrderPermissions()->canManage($order, $user)) {
                        $event->sender->registerJs("(function() {
                            new Craft.GiftVoucher.CpAddVoucher(" . Json::encode($order->id) . ");
                        })();");
                    }
                }
            }
        });

        // Klaviyo Connect Plugin. Craft loads plugins in handle order, so it hasn't been created yet and `getPlugin()` would
        // return null. The class check covers it being enabled while its files are missing.
        if (Craft::$app->getPlugins()->isPluginEnabled('klaviyoconnect') && class_exists(Track::class)) {
            Event::on(Track::class, Track::ADD_LINE_ITEM_CUSTOM_PROPERTIES, [$this->getKlaviyoConnect(), 'addLineItemCustomProperties']);
        }

        if (Craft::$app->getRequest()->getIsCpRequest()) {
            Event::on(Plugins::class, Plugins::EVENT_AFTER_SAVE_PLUGIN_SETTINGS, function(PluginEvent $event): void {
                if ($event->plugin === $this) {
                    $this->getCodes()->saveFieldLayout();
                }
            });
        }
    }

    private function _registerElementTypes(): void
    {
        Event::on(Elements::class, Elements::EVENT_REGISTER_ELEMENT_TYPES, function(RegisterComponentTypesEvent $event): void {
            $event->types[] = Code::class;
            $event->types[] = Voucher::class;
        });
    }

    private function _registerCodePermissions(): void
    {
        $requireCodePermission = function(ActionEvent $event): void {
            $request = $event->sender->request;

            // Core controllers differ in parameter precedence, so neither source may hide a Code request.
            foreach ([$request->getQueryParam('elementType'), $request->getBodyParam('elementType')] as $elementType) {
                if (!is_string($elementType) || !is_a($elementType, Code::class, true)) {
                    continue;
                }

                $event->sender->requireCpRequest();
                $event->sender->requirePermission('giftVoucher-manageCodes');

                return;
            }
        };

        $controllerClasses = [
            ElementIndexesController::class,
            ElementSelectorModalsController::class,
            RelationalFieldsController::class,
        ];

        // Element search was added after Craft 5.0, so keep the plugin's existing minimum intact.
        if (class_exists(ElementSearchController::class)) {
            $controllerClasses[] = ElementSearchController::class;
        }

        foreach ($controllerClasses as $controllerClass) {
            Event::on($controllerClass, ElementIndexesController::EVENT_BEFORE_ACTION, $requireCodePermission);
        }

        Event::on(AppController::class, AppController::EVENT_BEFORE_ACTION, function(ActionEvent $event): void {
            if ($event->action->id !== 'render-elements') {
                return;
            }

            foreach ($event->sender->request->getBodyParam('elements', []) as $element) {
                $elementType = $element['type'] ?? null;

                if (is_string($elementType) && is_a($elementType, Code::class, true)) {
                    $event->sender->requireCpRequest();
                    $event->sender->requirePermission('giftVoucher-manageCodes');

                    return;
                }
            }
        });
    }

    private function _registerFieldTypes(): void
    {
        Event::on(Fields::class, Fields::EVENT_REGISTER_FIELD_TYPES, function(RegisterComponentTypesEvent $event): void {
            $event->types[] = Vouchers::class;
            $event->types[] = Codes::class;
        });
    }

    private function _registerPurchasableTypes(): void
    {
        Event::on(Purchasables::class, Purchasables::EVENT_REGISTER_PURCHASABLE_ELEMENT_TYPES, function(RegisterComponentTypesEvent $event): void {
            $event->types[] = Voucher::class;
        });
    }

    private function _registerPermissions(): void
    {
        Event::on(UserPermissions::class, UserPermissions::EVENT_REGISTER_PERMISSIONS, function(RegisterUserPermissionsEvent $event): void {
            $voucherTypes = $this->getVoucherTypes()->getAllVoucherTypes();

            $voucherTypePermissions = [];

            foreach ($voucherTypes as $voucherType) {
                $suffix = ':' . $voucherType->uid;
                $voucherTypePermissions['giftVoucher-manageVoucherType' . $suffix] = ['label' => Craft::t('gift-voucher', 'Manage “{type}” vouchers', ['type' => $voucherType->name])];
            }

            $event->permissions[] = [
                'heading' => Craft::t('gift-voucher', 'Gift Vouchers'),
                'permissions' => [
                    'giftVoucher-manageVouchers' => ['label' => Craft::t('gift-voucher', 'Manage vouchers'), 'nested' => $voucherTypePermissions],
                    'giftVoucher-manageCodes' => ['label' => Craft::t('gift-voucher', 'Manage codes')],
                    'giftVoucher-bulkGenerateCodes' => ['label' => Craft::t('gift-voucher', 'Bulk generate codes')],
                ],
            ];
        });
    }

    private function _registerAdjusters(): void
    {
        Event::on(OrderAdjustments::class, OrderAdjustments::EVENT_REGISTER_ORDER_ADJUSTERS, function(RegisterComponentTypesEvent $event): void {
            $settings = $this->getSettings();

            // Re-order the built-in adjusters to ensure gift vouchers are applied before tax.
            if ($settings->registerAdjuster === 'beforeTax') {
                $types = $event->types;

                // Find the Tax adjuster, it should go before that, but if it's not found (Commerce Lite), append
                $taxKey = array_search(Tax::class, $event->types);

                if ($taxKey !== false) {
                    array_splice($types, $taxKey, 0, GiftVoucherAdjuster::class);
                } else {
                    $types[] = GiftVoucherAdjuster::class;
                }

                // Tax can still lower the total after vouchers are applied (removing included tax outside the tax zone,
                // or for a valid VAT ID), so trim the voucher adjustments once every other adjuster has run.
                $types[] = GiftVoucherLimitAdjuster::class;

                $event->types = $types;
            } elseif ($settings->registerAdjuster === 'afterTax') {
                $event->types[] = GiftVoucherAdjuster::class;
            }
        });
    }

    private function _registerVariable(): void
    {
        Event::on(CraftVariable::class, CraftVariable::EVENT_INIT, function(Event $event): void {
            $event->sender->set('giftVoucher', GiftVoucherVariable::class);
        });
    }

    private function _registerProjectConfigEventHandlers(): void
    {
        $projectConfigService = Craft::$app->getProjectConfig();
        $voucherTypeService = $this->getVoucherTypes();
        $codesService = $this->getCodes();

        $projectConfigService->onAdd(VoucherTypes::CONFIG_VOUCHERTYPES_KEY . '.{uid}', [$voucherTypeService, 'handleChangedVoucherType'])
            ->onUpdate(VoucherTypes::CONFIG_VOUCHERTYPES_KEY . '.{uid}', [$voucherTypeService, 'handleChangedVoucherType'])
            ->onRemove(VoucherTypes::CONFIG_VOUCHERTYPES_KEY . '.{uid}', [$voucherTypeService, 'handleDeletedVoucherType']);

        $projectConfigService->onAdd(CodesService::CONFIG_FIELDLAYOUT_KEY, [$codesService, 'handleChangedFieldLayout'])
            ->onUpdate(CodesService::CONFIG_FIELDLAYOUT_KEY, [$codesService, 'handleChangedFieldLayout'])
            ->onRemove(CodesService::CONFIG_FIELDLAYOUT_KEY, [$codesService, 'handleDeletedFieldLayout']);

        Event::on(Fields::class, Fields::EVENT_AFTER_DELETE_FIELD, [$voucherTypeService, 'pruneDeletedField']);
        Event::on(Sites::class, Sites::EVENT_AFTER_DELETE_SITE, [$voucherTypeService, 'pruneDeletedSite']);

        Event::on(ProjectConfig::class, ProjectConfig::EVENT_REBUILD, function(RebuildConfigEvent $event): void {
            $event->config['giftVoucher'] = ProjectConfigData::rebuildProjectConfig();
        });
    }

    private function _registerCpRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, function(RegisterUrlRulesEvent $event): void {
            $event->rules = array_merge($event->rules, [
                'gift-voucher/voucher-types/new' => 'gift-voucher/voucher-types/edit',
                'gift-voucher/voucher-types/<voucherTypeId:\d+>' => 'gift-voucher/voucher-types/edit',

                'gift-voucher/vouchers/<voucherTypeHandle:{handle}>' => 'gift-voucher/vouchers/index',
                'gift-voucher/vouchers/<voucherTypeHandle:{handle}>/new' => 'gift-voucher/vouchers/edit',
                'gift-voucher/vouchers/<voucherTypeHandle:{handle}>/new/<siteHandle:\w+>' => 'gift-voucher/vouchers/edit',
                'gift-voucher/vouchers/<voucherTypeHandle:{handle}>/<voucherId:\d+>' => 'gift-voucher/vouchers/edit',
                'gift-voucher/vouchers/<voucherTypeHandle:{handle}>/<voucherId:\d+>/<siteHandle:\w+>' => 'gift-voucher/vouchers/edit',

                'gift-voucher/codes/new' => 'gift-voucher/codes/edit',
                'gift-voucher/codes/<codeId:\d+>' => 'gift-voucher/codes/edit',

                'gift-voucher/codes/bulk-generate' => 'gift-voucher/codes/bulk-generate',

                'gift-voucher/settings' => 'gift-voucher/settings/index',
                'gift-voucher/settings/<settingsNavItem:{handle}>' => 'gift-voucher/settings/index',
            ]);
        });
    }

    private function _registerCpTwigExtensions(): void
    {
        Craft::$app->view->registerTwigExtension(new CpExtensions());
    }

    private function _registerFieldLayoutListener(): void
    {
        Event::on(FieldLayout::class, FieldLayout::EVENT_DEFINE_NATIVE_FIELDS, function(DefineFieldLayoutFieldsEvent $event) {
            /** @var FieldLayout $fieldLayout */
            $fieldLayout = $event->sender;

            if ($fieldLayout->type == Voucher::class) {
                $event->fields[] = TitleField::class;
            }
        });
    }

    private function _registerResaveCommand(): void
    {
        if (!Craft::$app instanceof ConsoleApplication) {
            return;
        }

        Event::on(ResaveController::class, ConsoleController::EVENT_DEFINE_ACTIONS, function(DefineConsoleActionsEvent $event) {
            $event->actions['gift-voucher-vouchers'] = [
                'action' => function(): int {
                    $controller = Craft::$app->controller;

                    return $controller->resaveElements(Voucher::class);
                },
                'options' => [],
                'helpSummary' => 'Re-saves Gift Voucher vouchers.',
            ];

            $event->actions['gift-voucher-codes'] = [
                'action' => function(): int {
                    $controller = Craft::$app->controller;

                    return $controller->resaveElements(Code::class);
                },
                'options' => [],
                'helpSummary' => 'Re-saves Gift Voucher codes.',
            ];
        });
    }

}
