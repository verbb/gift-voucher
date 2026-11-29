<?php
namespace verbb\giftvoucher\controllers;

use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Voucher;
use verbb\giftvoucher\models\VoucherType;
use verbb\giftvoucher\models\VoucherTypeSite;

use Craft;
use craft\web\Controller;

use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class VoucherTypesController extends Controller
{
    // Public Methods
    // =========================================================================

    public function init(): void
    {
        $this->requireCpRequest();
        $this->requirePermission('giftVoucher-manageVoucherTypes');

        parent::init();
    }

    public function actionEdit(int $voucherTypeId = null, VoucherType $voucherType = null): Response
    {
        $variables = [
            'voucherTypeId' => $voucherTypeId,
            'voucherType' => $voucherType,
            'brandNewVoucherType' => false,
        ];

        if (empty($variables['voucherType'])) {
            if (!empty($variables['voucherTypeId'])) {
                $voucherTypeId = $variables['voucherTypeId'];
                $variables['voucherType'] = GiftVoucher::$plugin->getVoucherTypes()->getVoucherTypeById($voucherTypeId);

                if (!$variables['voucherType']) {
                    throw new NotFoundHttpException();
                }
            } else {
                $variables['voucherType'] = new VoucherType();
                $variables['brandNewVoucherType'] = true;
            }
        }

        if (!empty($variables['voucherTypeId'])) {
            $variables['title'] = $variables['voucherType']->name;
        } else {
            $variables['title'] = Craft::t('gift-voucher', 'Create a Voucher Type');
        }

        return $this->renderTemplate('gift-voucher/voucher-types/_edit', $variables);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();

        $voucherType = new VoucherType();

        $request = Craft::$app->getRequest();

        $voucherType->id = $request->getBodyParam('voucherTypeId');
        $voucherType->name = $request->getBodyParam('name');
        $voucherType->handle = $request->getBodyParam('handle');
        $voucherType->skuFormat = $request->getBodyParam('skuFormat');
        $voucherType->descriptionFormat = $request->getBodyParam('descriptionFormat');

        // Site-specific settings
        $allSiteSettings = [];

        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $postedSettings = $request->getBodyParam('sites.' . $site->handle);

            $siteSettings = new VoucherTypeSite();
            $siteSettings->siteId = $site->id;
            $siteSettings->hasUrls = !empty($postedSettings['uriFormat']);

            if ($siteSettings->hasUrls) {
                $siteSettings->uriFormat = $postedSettings['uriFormat'];
                $siteSettings->template = $postedSettings['template'];
            } else {
                $siteSettings->uriFormat = null;
                $siteSettings->template = null;
            }

            $allSiteSettings[$site->id] = $siteSettings;
        }

        // URI formats are rendered as unsandboxed Twig, so only admins can change them
        if (!Craft::$app->getUser()->getIsAdmin()) {
            $this->_requireUnchangedUriFormats($voucherType->id, $allSiteSettings);
        }

        $voucherType->setSiteSettings($allSiteSettings);

        // Set the voucher type field layout
        $fieldLayout = Craft::$app->getFields()->assembleLayoutFromPost();
        $fieldLayout->type = Voucher::class;
        $voucherType->setFieldLayout($fieldLayout);

        // Save it
        if (GiftVoucher::$plugin->getVoucherTypes()->saveVoucherType($voucherType)) {
            Craft::$app->getSession()->setNotice(Craft::t('gift-voucher', 'Voucher type saved.'));

            return $this->redirectToPostedUrl($voucherType);
        }

        Craft::$app->getSession()->setError(Craft::t('gift-voucher', 'Couldn’t save voucher type.'));

        // Send the voucherType back to the template
        Craft::$app->getUrlManager()->setRouteParams([
            'voucherType' => $voucherType,
        ]);

        return null;
    }

    public function actionDelete(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $voucherTypeId = Craft::$app->getRequest()->getRequiredParam('id');
        GiftVoucher::$plugin->getVoucherTypes()->deleteVoucherTypeById($voucherTypeId);

        return $this->asJson(['success' => true]);
    }


    // Private Methods
    // =========================================================================

    private function _requireUnchangedUriFormats(mixed $voucherTypeId, array $allSiteSettings): void
    {
        $existingSiteSettings = [];

        if ($voucherTypeId) {
            $existingVoucherType = GiftVoucher::$plugin->getVoucherTypes()->getVoucherTypeById((int)$voucherTypeId);

            if ($existingVoucherType) {
                $existingSiteSettings = $existingVoucherType->getSiteSettings();
            }
        }

        foreach ($allSiteSettings as $siteId => $siteSettings) {
            $uriFormat = (string)$siteSettings->uriFormat;
            $existingUriFormat = (string)($existingSiteSettings[$siteId]->uriFormat ?? '');

            // Removing a URI format is always allowed
            if ($uriFormat !== '' && $uriFormat !== $existingUriFormat) {
                throw new ForbiddenHttpException('Only admins can change voucher type URI formats.');
            }
        }
    }
}
