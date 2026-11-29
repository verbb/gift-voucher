<?php
namespace verbb\giftvoucher\controllers;

use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;

use Craft;
use craft\helpers\StringHelper;
use craft\web\Controller;

use craft\commerce\Plugin as Commerce;

use yii\web\BadRequestHttpException;
use yii\web\HttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class DownloadsController extends Controller
{
    // Properties
    // =========================================================================

    protected $allowAnonymous = true;


    // Public Methods
    // =========================================================================

    public function actionPdf()
    {
        $request = Craft::$app->getRequest();

        $codes = [];
        $order = [];
        $lineItem = null;

        $number = $request->getParam('number', '');
        $option = $request->getParam('option', '');
        $lineItemId = $request->getParam('lineItemId', '');
        $codeUid = $request->getParam('codeUid', '');

        $format = $request->getParam('format');
        $attach = $request->getParam('attach');

        // Sequential code IDs would let anyone fetch any voucher, so single codes are only looked up by UID
        if ($request->getParam('codeId') !== null) {
            throw new BadRequestHttpException('Voucher PDFs for a single code must use the code’s UID.');
        }

        if (!is_string($number) || !is_string($lineItemId) || !is_string($codeUid)) {
            throw new BadRequestHttpException('Voucher PDF identifiers must be strings.');
        }

        if ($number) {
            $order = Commerce::getInstance()->getOrders()->getOrderByNumber($number);

            if (!$order) {
                throw new HttpException('No Order Found');
            }
        }

        if ($lineItemId) {
            $lineItem = Commerce::getInstance()->getLineItems()->getLineItemById((int)$lineItemId);

            // A line item is only valid alongside the order number it belongs to
            if (!$lineItem || !$order || (int)$lineItem->orderId !== (int)$order->id) {
                throw new NotFoundHttpException('Line item not found.');
            }
        }

        if ($codeUid) {
            // Element query params accept wildcards, so only an exact UID may reach the query
            if (!StringHelper::isUUID($codeUid)) {
                throw new NotFoundHttpException('Voucher code not found.');
            }

            // `Elements::getElementByUid()` needs Craft 3.5.13, so query directly to support every 3.5 release
            $code = Code::find()
                ->uid($codeUid)
                ->status(null)
                ->one();

            if (!$code) {
                throw new NotFoundHttpException('Voucher code not found.');
            }

            $codes = [$code];
            $order = $code->order;
        }

        $pdf = GiftVoucher::getInstance()->getPdf()->renderPdf($codes, $order, $lineItem, $option);
        $filenameFormat = GiftVoucher::getInstance()->getSettings()->voucherCodesPdfFilenameFormat;

        $fileName = $this->getView()->renderObjectTemplate($filenameFormat, $order);

        if (!$fileName) {
            if ($order) {
                $fileName = 'Voucher-' . $order->number;
            } elseif ($codes) {
                $fileName = 'Voucher-' . $codes[0]->codeKey;
            }
        }

        $options = [
            'mimeType' => 'application/pdf',
        ];

        if ($attach) {
            $options['inline'] = true;
        }

        if ($format === 'plain') {
            return $pdf;
        } else {
            return Craft::$app->getResponse()->sendContentAsFile($pdf, $fileName . '.pdf', $options);
        }
    }
}
