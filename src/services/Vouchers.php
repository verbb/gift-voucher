<?php
namespace verbb\giftvoucher\services;

use craft\commerce\enums\LineItemType;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Voucher;

use Craft;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\events\SiteEvent;
use craft\helpers\Assets;
use craft\helpers\Db;
use craft\helpers\Queue;
use craft\models\Site;
use craft\queue\jobs\ResaveElements;

use craft\commerce\Plugin as Commerce;
use craft\commerce\db\Table;
use craft\commerce\events\DeleteStoreEvent;
use craft\commerce\events\MailEvent;
use craft\commerce\helpers\ProjectConfigData;
use craft\commerce\models\Store;

use yii\base\ActionEvent;
use yii\base\Component;

use DateTime;
use DateTimeZone;
use Throwable;

class Vouchers extends Component
{
    // Properties
    // =========================================================================

    private array $_pdfPaths = [];


    // Public Methods
    // =========================================================================

    public function getVoucherById(int $id, $siteId = null): ?Voucher
    {
        /* @noinspection PhpIncompatibleReturnTypeInspection */
        return Craft::$app->getElements()->getElementById($id, Voucher::class, $siteId);
    }

    /**
     * The first-run checklist's done steps, or null when the landing page shows the Vouchers index: on installs from before the checklist, and once the first voucher exists.
     */
    public function getSetupSteps(): ?array
    {
        // Craft records the install date per environment, so this needs no storage of its own. A missing date is an existing install.
        $installDate = Craft::$app->getPlugins()->getStoredPluginInfo(GiftVoucher::$plugin->id)['installDate'] ?? null;

        if (!$installDate instanceof DateTime || $installDate < new DateTime(GiftVoucher::SETUP_CHECKLIST_SINCE, new DateTimeZone('UTC'))) {
            return null;
        }

        // Trashed vouchers count, so deleting a test one doesn't bring setup back.
        if (Voucher::find()->site('*')->status(null)->trashed(null)->exists()) {
            return null;
        }

        return [
            'voucherType' => (bool)GiftVoucher::$plugin->getVoucherTypes()->getAllVoucherTypes(),
        ];
    }

    /**
     * Moves vouchers off a store's shipping categories before Commerce deletes them with the store, which the database would refuse.
     */
    public function handleBeforeApplyStoreDelete(DeleteStoreEvent $event): void
    {
        $storeId = $event->store->id;

        // Update the rows directly, as this has to include trashed vouchers and categories that Commerce has hidden.
        $condition = ['shippingCategoryId' => (new Query())->select('id')->from(Table::SHIPPINGCATEGORIES)->where(['storeId' => $storeId])];

        if (!(new Query())->from('{{%giftvoucher_vouchers}}')->where($condition)->exists()) {
            return;
        }

        // Craft deploys deletions first, so the store that replaces this one might not exist or be the primary one yet.
        ProjectConfigData::ensureAllStoresProcessed();

        $commerce = Commerce::getInstance();
        $shippingCategories = $commerce->getShippingCategories();

        // The default category of the primary store, or of another store if the primary one can't be used
        $newCategory = $commerce->getStores()->getAllStores()
            ->filter(fn(Store $store): bool => $store->id !== $storeId)
            ->sortByDesc('primary')
            ->flatMap(fn(Store $store) => $shippingCategories->getAllShippingCategories($store->id)->sortByDesc('default'))
            ->first();

        if (!$newCategory) {
            return;
        }

        // Keep what staff chose where the new store has a category with the same handle
        foreach ($shippingCategories->getAllShippingCategories($storeId) as $category) {
            if ($match = $shippingCategories->getShippingCategoryByHandle($category->handle, $newCategory->storeId)) {
                Db::update('{{%giftvoucher_vouchers}}', ['shippingCategoryId' => $match->id], ['shippingCategoryId' => $category->id]);
            }
        }

        Db::update('{{%giftvoucher_vouchers}}', ['shippingCategoryId' => $newCategory->id], $condition);
    }

    public function afterSaveSiteHandler(SiteEvent $event): void
    {
        if ($event->isNew && isset($event->oldPrimarySiteId)) {
            $oldPrimarySiteId = $event->oldPrimarySiteId;

            $elementTypes = [
                Voucher::class,
            ];

            foreach ($elementTypes as $elementType) {
                Queue::push(new ResaveElements([
                    'elementType' => $elementType,
                    'criteria' => [
                        'siteId' => $oldPrimarySiteId,
                        'status' => null,
                    ],
                ]));
            }
        }
    }

    /**
     * Lets a voucher's Live Preview load when its site is on a different domain from the control panel. The preview sends
     * cookies, and Craft allows any origin for it, which browsers refuse for a request with cookies.
     */
    public function handleAfterLivePreviewAction(ActionEvent $event): void
    {
        $controller = $event->sender;

        // The action comes from the preview's token, so this only applies to the previews that the plugin started
        if ($event->action->id !== 'preview' || ($controller->actionParams['previewAction'] ?? null) !== 'gift-voucher/vouchers-preview/preview-voucher') {
            return;
        }

        $headers = $controller->response->getHeaders();
        $origin = $controller->request->getOrigin();

        // Leave a header that the site has set itself, such as with Craft's CORS filter
        if (!$origin || $headers->get('Access-Control-Allow-Origin') !== '*' || !in_array($this->_getHost($origin), $this->_getControlPanelHosts(), true)) {
            return;
        }

        $headers->set('Access-Control-Allow-Origin', $origin);
        $headers->add('Vary', 'Origin');
    }

    public function onBeforeSendEmail(MailEvent $event): void
    {
        $order = $event->order;
        $commerceEmail = $event->commerceEmail;

        $settings = GiftVoucher::$plugin->getSettings();

        try {
            // Don't proceed further if there's no voucher in this order
            $hasVoucher = false;

            foreach ($order->lineItems as $lineItem) {
                if ($lineItem->type === LineItemType::Purchasable && is_a($lineItem->purchasable, Voucher::class)) {
                    $hasVoucher = true;

                    break;
                }
            }

            // No voucher in the order?
            if (!$hasVoucher) {
                return;
            }

            // Check this is an email we want to attach the voucher PDF to
            $matchedEmail = $settings->attachPdfToEmails[$commerceEmail->uid] ?? null;

            if (!$matchedEmail) {
                return;
            }

            // Generate the PDF for the order
            $pdf = $this->_renderEmailPdf($event);

            if (!$pdf) {
                return;
            }

            // Save it in a temp location, so we can attach it
            $pdfPath = Assets::tempFilePath('pdf');
            file_put_contents($pdfPath, $pdf);

            // Generate the filename correctly.
            $filenameFormat = $settings->voucherCodesPdfFilenameFormat;
            $fileName = Craft::$app->getView()->renderObjectTemplate($filenameFormat, $order);

            if (!$fileName) {
                $fileName = 'Gift-Voucher';
            }

            if (!$pdfPath) {
                return;
            }

            $craftEmail = $event->craftEmail;
            $event->craftEmail->attach($pdfPath, ['fileName' => $fileName . '.pdf', 'contentType' => 'application/pdf']);

            // Store for later
            $this->_pdfPaths[] = $pdfPath;
        } catch (Throwable $e) {
            $error = Craft::t('gift-voucher', 'PDF unable to be attached to “{email}” for order “{order}”. Error: {error} {file}:{line}', [
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'email' => $commerceEmail->name,
                'order' => $order->getShortNumber(),
            ]);

            GiftVoucher::error($error);
        }
    }

    public function onAfterSendEmail(MailEvent $event): void
    {
        // Clear out any generated PDFs
        foreach ($this->_pdfPaths as $pdfPath) {
            unlink($pdfPath);
        }

        // Forget the deleted files so later emails in the same request or queue run don't unlink them again.
        $this->_pdfPaths = [];
    }


    // Private Methods
    // =========================================================================

    private function _renderEmailPdf(MailEvent $event): string
    {
        $pdfs = GiftVoucher::$plugin->getPdf();
        $order = $event->order;

        // Commerce 5.5 and later has already switched to the email's site. Earlier releases only switch the language.
        $orderSite = method_exists($event->commerceEmail, 'getRenderSite') ? null : $order->getOrderSite();

        if (!$orderSite) {
            return $pdfs->renderPdf([], $order, null, null);
        }

        $sites = Craft::$app->getSites();
        $originalSite = $sites->getCurrentSite();
        $language = Craft::$app->language;

        try {
            // Setting the site can change the language, so put back the one Commerce chose for the email.
            $sites->setCurrentSite($orderSite);
            Craft::$app->language = $language;

            return $pdfs->renderPdf([], $order, null, null);
        } finally {
            $sites->setCurrentSite($originalSite);
            Craft::$app->language = $language;
        }
    }

    /**
     * The control panel has its own URL if `baseCpUrl` is set. Otherwise it's available on each site's domain.
     */
    private function _getControlPanelHosts(): array
    {
        $baseCpUrl = Craft::$app->getConfig()->getGeneral()->baseCpUrl;
        $urls = $baseCpUrl ? [$baseCpUrl] : array_map(static fn(Site $site): ?string => $site->getBaseUrl(), Craft::$app->getSites()->getAllSites());

        return array_filter(array_map(fn(?string $url): ?string => $this->_getHost((string)$url), $urls));
    }

    /**
     * Leaves out the scheme, as a server can send visitors to HTTPS when the URL in Craft's settings still uses HTTP.
     * Browsers send the domain in lower case and leave out a default port, which a setting might not.
     */
    private function _getHost(string $url): ?string
    {
        $parts = parse_url($url);

        if (!isset($parts['host'])) {
            return null;
        }

        $port = $parts['port'] ?? null;

        return strtolower($parts['host']) . (in_array($port, [null, 80, 443], true) ? '' : ':' . $port);
    }
}
