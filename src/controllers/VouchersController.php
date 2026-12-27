<?php
namespace verbb\giftvoucher\controllers;

use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\helpers\VoucherHelper;
use verbb\giftvoucher\storage\Session;

use Craft;
use craft\base\Element;
use craft\errors\InvalidElementException;
use craft\helpers\Cp;
use craft\helpers\ElementHelper;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\models\Site;
use craft\web\Controller;

use yii\base\Exception;
use yii\base\Model;
use yii\web\BadRequestHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\HttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;
use yii\web\ServerErrorHttpException;

use Throwable;

use craft\commerce\elements\Order;

class VouchersController extends Controller
{
    // Public Methods
    // =========================================================================

    public function init(): void
    {
        $this->requirePermission('giftVoucher-manageVouchers');

        parent::init();
    }

    public function actionIndex(?string $voucherTypeHandle = null): Response
    {
        // A voucher type's own URL always shows the index, even while the landing page shows the setup checklist.
        $variables = $voucherTypeHandle !== null ? compact('voucherTypeHandle') : [];

        return $this->renderTemplate('gift-voucher/vouchers/index', $variables);
    }

    public function actionEdit(string $voucherTypeHandle, ?int $voucherId = null, ?string $siteHandle = null, ?Voucher $voucher = null): Response
    {
        $variables = compact('voucherTypeHandle', 'voucherId', 'voucher');

        if ($siteHandle !== null) {
            $variables['site'] = Craft::$app->getSites()->getSiteByHandle($siteHandle);

            if (!$variables['site']) {
                throw new NotFoundHttpException('Invalid site handle: ' . $siteHandle);
            }
        }

        $this->_prepEditVoucherVariables($variables);

        $voucher = $variables['voucher'];

        if ($voucher->id === null) {
            $variables['title'] = Craft::t('gift-voucher', 'Create a new voucher');
        } else {
            $variables['title'] = $voucher->title;
        }

        // Can't just use the entry's getCpEditUrl() because that might include the site handle when we don't want it
        $variables['baseCpEditUrl'] = 'gift-voucher/vouchers/' . $variables['voucherTypeHandle'] . '/{id}';

        // Set the "Continue Editing" URL
        $variables['continueEditingUrl'] = $variables['baseCpEditUrl'] . (Craft::$app->getIsMultiSite() && Craft::$app->getSites()->currentSite->id !== $variables['site']->id ? '/' . $variables['site']->handle : '');

        $this->_prepVariables($variables);

        // Enable Live Preview?
        if (!Craft::$app->getRequest()->isMobileBrowser(true) && GiftVoucher::$plugin->getVoucherTypes()->isVoucherTypeTemplateValid($variables['voucherType'], $variables['site']->id)) {
            $this->getView()->registerJs('Craft.LivePreview.init(' . Json::encode([
                    'fields' => '#title-field, #fields > .flex-fields > .field',
                    'extraFields' => '#details',
                    'previewUrl' => $voucher->getUrl(),
                    'previewAction' => Craft::$app->getSecurity()->hashData('gift-voucher/vouchers-preview/preview-voucher'),
                    'previewParams' => [
                        'typeId' => $variables['voucherType']->id,
                        'voucherId' => $voucher->id,
                        'siteId' => $voucher->siteId,
                    ],
                ]) . ');');

            $variables['showPreviewBtn'] = true;

            // Should we show the Share button too?
            if ($voucher->id !== null) {
                // If the voucher is enabled, use its main URL as its share URL.
                if ($voucher->getStatus() == Voucher::STATUS_LIVE) {
                    $variables['shareUrl'] = $voucher->getUrl();
                } else {
                    $variables['shareUrl'] = UrlHelper::actionUrl('gift-voucher/vouchers-preview/share-voucher', [
                        'voucherId' => $voucher->id,
                        'siteId' => $voucher->siteId,
                    ]);
                }
            }
        } else {
            $variables['showPreviewBtn'] = false;
        }

        return $this->renderTemplate('gift-voucher/vouchers/_edit', $variables);
    }

    public function actionDelete(): ?Response
    {
        $this->requirePostRequest();

        $voucherId = Craft::$app->getRequest()->getRequiredParam('voucherId');

        // Deleting a voucher removes it from every site, so look on every site the user can edit, not just the current one.
        // Without any, Craft would search the current site.
        $siteIds = Craft::$app->getSites()->getEditableSiteIds();
        $voucher = $siteIds ? GiftVoucher::$plugin->getVouchers()->getVoucherById($voucherId, $siteIds) : null;

        if (!$voucher) {
            throw new Exception(Craft::t('gift-voucher', 'No voucher exists with the ID “{id}”.', ['id' => $voucherId]));
        }

        $this->enforceVoucherPermissions($voucher);

        if (!Craft::$app->getElements()->deleteElement($voucher)) {
            if (Craft::$app->getRequest()->getAcceptsJson()) {
                return $this->asJson(['success' => false]);
            }

            Craft::$app->getSession()->setError(Craft::t('gift-voucher', 'Couldn’t delete voucher.'));
            Craft::$app->getUrlManager()->setRouteParams([
                'voucher' => $voucher,
            ]);

            return null;
        }

        if (Craft::$app->getRequest()->getAcceptsJson()) {
            return $this->asJson(['success' => true]);
        }

        Craft::$app->getSession()->setNotice(Craft::t('gift-voucher', 'Voucher deleted.'));

        return $this->redirectToPostedUrl($voucher);
    }

    public function actionSave(bool $duplicate = false): ?Response
    {
        $this->requirePostRequest();

        // Get the requested voucher
        $oldVoucher = VoucherHelper::voucherFromPost($this->request);
        $this->enforceVoucherPermissions($oldVoucher);
        $elementsService = Craft::$app->getElements();

        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            // If we're duplicating the voucher, swap $voucher with the duplicate
            if ($duplicate) {
                try {
                    $voucher = VoucherHelper::duplicateFromPost($oldVoucher, $this->request);
                    // Craft leaves a copy in its essentials scenario, which skips the SKU checks when the copy is turned off
                    $voucher->setScenario(Model::SCENARIO_DEFAULT);
                } catch (InvalidElementException $e) {
                    $transaction->rollBack();

                    /** @var Voucher $clone */
                    $clone = $e->element;

                    if ($this->request->getAcceptsJson()) {
                        return $this->asJson([
                            'success' => false,
                            'errors' => $clone->getErrors(),
                        ]);
                    }

                    Craft::$app->getSession()->setError(Craft::t('gift-voucher', 'Couldn’t duplicate voucher.'));

                    // Send the original voucher back to the template, with any validation errors on the clone
                    $oldVoucher->addErrors($clone->getErrors());

                    Craft::$app->getUrlManager()->setRouteParams([
                        'voucher' => $oldVoucher,
                    ]);

                    return null;
                } catch (Throwable $e) {
                    throw new ServerErrorHttpException(Craft::t('gift-voucher', 'An error occurred when duplicating the voucher.'), 0, $e);
                }
            } else {
                $voucher = $oldVoucher;
            }

            $copySku = $voucher->sku;

            // Now populate the rest of it from the post data
            VoucherHelper::populateVoucherFromPost($voucher, $this->request);

            // Save the voucher (finally!)
            if ($voucher->enabled && $voucher->enabledForSite) {
                $voucher->setScenario(Element::SCENARIO_LIVE);
            }

            $success = $elementsService->saveElement($voucher);

            if (!$success && $duplicate) {
                // A copy can't use a SKU that's taken, so keep its temporary one until staff enter another. One that's too long still needs its error.
                if ($voucher->sku && mb_strlen($voucher->sku) <= 255 && $voucher->hasErrors('sku')) {
                    $voucher->sku = $copySku;
                }

                // Try again with the voucher disabled
                $voucher->enabled = false;
                $voucher->setScenario(Model::SCENARIO_DEFAULT);
                $success = $elementsService->saveElement($voucher);
            }

            if (!$success) {
                $transaction->rollBack();
                $voucher->resetGeneratedSku();

                if ($this->request->getAcceptsJson()) {
                    return $this->asJson([
                        'success' => false,
                        'errors' => $voucher->getErrors(),
                    ]);
                }

                Craft::$app->getSession()->setError(Craft::t('gift-voucher', 'Couldn’t save voucher.'));

                if ($duplicate) {
                    // Add validation errors on the original voucher
                    $oldVoucher->addErrors($voucher->getErrors());

                    // Show the price that was entered, but only beside its error
                    if ($voucher->hasErrors('price')) {
                        $oldVoucher->setInvalidPrice($voucher->getInvalidPrice());
                    }
                }

                Craft::$app->getUrlManager()->setRouteParams([
                    'voucher' => $oldVoucher,
                ]);

                return null;
            }

            $transaction->commit();
        } catch (Throwable $e) {
            $transaction->rollBack();

            throw $e;
        }

        if ($this->request->getAcceptsJson()) {
            return $this->asJson([
                'success' => true,
                'id' => $voucher->id,
                'title' => $voucher->title,
                'status' => $voucher->getStatus(),
                'url' => $voucher->getUrl(),
                'cpEditUrl' => $voucher->getCpEditUrl(),
            ]);
        }

        Craft::$app->getSession()->setNotice(Craft::t('gift-voucher', 'Voucher saved.'));

        return $this->redirectToPostedUrl($voucher);
    }

    public function actionDuplicate()
    {
        return $this->runAction('save', ['duplicate' => true]);
    }

    public function actionGetModalBody()
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $orderId = filter_var($this->request->getRequiredBodyParam('orderId'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        if ($orderId === false) {
            throw new BadRequestHttpException('Invalid order ID.');
        }

        $order = Order::find()->id($orderId)->one();

        if (!$order) {
            throw new NotFoundHttpException('Order not found.');
        }

        $user = Craft::$app->getUser()->getIdentity();

        if (!$user || !GiftVoucher::$plugin->getOrderPermissions()->canManage($order, $user)) {
            throw new ForbiddenHttpException('You are not authorized to manage vouchers for this order.');
        }

        $codeMasking = GiftVoucher::$plugin->getCodeMasking();
        $canViewCodes = $codeMasking->canViewCodes();

        $variables = [
            'order' => $order,
            'codes' => array_map(static fn(Code $code): array => [
                'id' => $code->id,
                'label' => $canViewCodes ? $code->codeKey : $codeMasking->maskCode($code->codeKey),
            ], GiftVoucher::$plugin->getCodeStorage()->getCodes($order)),
            // Session code storage only knows the codes added in the current browser.
            'usesSessionStorage' => GiftVoucher::$plugin->getCodeStorage() instanceof Session,
        ];

        $html = $this->getView()->renderTemplate('gift-voucher/vouchers/_modal', $variables);

        return $this->asJson([
            'success' => true,
            'html' => $html,
        ]);
    }


    // Protected Methods
    // =========================================================================

    protected function enforceVoucherPermissions(Voucher $voucher): void
    {
        $this->requirePermission('giftVoucher-manageVoucherType:' . $voucher->getType()->uid);
    }


    // Private Methods
    // =========================================================================

    private function _prepVariables(array &$variables): void
    {
        $variables['tabs'] = [];

        $voucherType = $variables['voucherType'];
        $voucher = $variables['voucher'];

        $form = $voucherType->getVoucherFieldLayout()->createForm($voucher);
        $variables['tabs'] = $form->getTabMenu();
        $variables['fieldsHtml'] = $form->render();
    }

    private function _prepEditVoucherVariables(array &$variables): void
    {
        if (!empty($variables['voucherTypeHandle'])) {
            $variables['voucherType'] = GiftVoucher::$plugin->getVoucherTypes()->getVoucherTypeByHandle($variables['voucherTypeHandle']);
        } elseif (!empty($variables['voucherTypeId'])) {
            $variables['voucherType'] = GiftVoucher::$plugin->getVoucherTypes()->getVoucherTypeById($variables['voucherTypeId']);
        }

        if (empty($variables['voucherType'])) {
            throw new NotFoundHttpException('Voucher Type not found');
        }

        // Get the site
        // ---------------------------------------------------------------------

        if (Craft::$app->getIsMultiSite()) {
            // Only use the sites that the voucher type is enabled for and the user has access to. Keep the editable
            // sites' order, so the first site matches the one the edit page's site menu selects by default.
            $voucherTypeSiteIds = array_keys($variables['voucherType']->getSiteSettings());
            $variables['siteIds'] = array_values(array_intersect(Craft::$app->getSites()->getEditableSiteIds(), $voucherTypeSiteIds));
        } else {
            $variables['siteIds'] = [Craft::$app->getSites()->getPrimarySite()->id];
        }

        if (!$variables['siteIds']) {
            throw new ForbiddenHttpException('User not permitted to edit content in any sites supported by this voucher type');
        }

        if (empty($variables['site'])) {
            // Links to a voucher name their site in the `site` query param. The current site is always the primary one in the control panel.
            $variables['site'] = Cp::requestedSite() ?? Craft::$app->getSites()->currentSite;

            if (!in_array($variables['site']->id, $variables['siteIds'], false)) {
                $variables['site'] = Craft::$app->getSites()->getSiteById($variables['siteIds'][0]);
            }

            $site = $variables['site'];
        } else {
            // Make sure they were requesting a valid site
            /** @var Site $site */
            $site = $variables['site'];

            if (!in_array($site->id, Craft::$app->getSites()->getEditableSiteIds(), false)) {
                throw new ForbiddenHttpException('User not permitted to edit content in this site');
            }

            // The index's site menu is shared by every voucher type, so a link can name a site this type isn't
            // enabled for. Vouchers only exist in their type's sites, so go with the first one, as entries do.
            if (!in_array($site->id, $variables['siteIds'], false)) {
                $site = $variables['site'] = Craft::$app->getSites()->getSiteById($variables['siteIds'][0]);
            }
        }

        if (!empty($variables['voucherTypeHandle'])) {
            $variables['voucherType'] = GiftVoucher::$plugin->getVoucherTypes()->getVoucherTypeByHandle($variables['voucherTypeHandle']);
        }

        if (empty($variables['voucherType'])) {
            throw new HttpException(400, Craft::t('gift-voucher', 'Wrong voucher type specified'));
        }

        // Get the voucher
        // ---------------------------------------------------------------------

        if (empty($variables['voucher'])) {
            if (!empty($variables['voucherId'])) {
                $variables['voucher'] = GiftVoucher::$plugin->getVouchers()->getVoucherById($variables['voucherId'], $variables['site']->id);

                if (!$variables['voucher']) {
                    throw new NotFoundHttpException('Voucher not found');
                }
            } else {
                $variables['voucher'] = new Voucher();
                $variables['voucher']->typeId = $variables['voucherType']->id;
                $variables['voucher']->enabled = true;
                $variables['voucher']->siteId = $site->id;
            }
        }

        if ($variables['voucher']->id) {
            $this->enforceVoucherPermissions($variables['voucher']);

            $variables['enabledSiteIds'] = Craft::$app->getElements()->getEnabledSiteIdsForElement($variables['voucher']->id);
            // The sites staff can copy a field's value from, the same as in a slideout
            $variables['copySiteIds'] = array_keys(ElementHelper::siteStatusesForElement($variables['voucher'], true));
        } else {
            $variables['enabledSiteIds'] = [];
            $variables['copySiteIds'] = [];

            foreach (Craft::$app->getSites()->getEditableSiteIds() as $site) {
                $variables['enabledSiteIds'][] = $site;
            }
        }
    }
}
