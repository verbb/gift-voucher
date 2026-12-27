<?php
namespace verbb\giftvoucher\services;

use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\events\PdfEvent;
use verbb\giftvoucher\events\PdfRenderOptionsEvent;

use Craft;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\web\View;

use craft\commerce\elements\Order;
use craft\commerce\models\LineItem;

use Dompdf\Dompdf;
use Dompdf\FontMetrics;
use Dompdf\Options;

use yii\base\Component;
use yii\base\ErrorException;
use yii\base\Exception;

class Pdf extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_BEFORE_RENDER_PDF = 'beforeRenderPdf';
    public const EVENT_AFTER_RENDER_PDF = 'afterRenderPdf';
    public const EVENT_MODIFY_RENDER_OPTIONS = 'modifyRenderOptions';


    // Properties
    // =========================================================================

    private ?string $_tempFontDir = null;


    // Public Methods
    // =========================================================================

    public function getPdfUrl(Order $order, ?LineItem $lineItem = null, mixed $option = null): string
    {
        // Attempt to use the order's site first, particularly when used in a queue
        $currentSite = $order->getOrderSite() ?? Craft::$app->getSites()->getCurrentSite();

        return UrlHelper::actionUrl('gift-voucher/downloads/pdf', array_filter([
            'number' => $order->number ?? null,
            'option' => $option ?? null,
            'lineItemUid' => $lineItem->uid ?? null,
            'site' => $currentSite->handle,
        ]));
    }

    public function getPdfUrlForCode(Code $code, mixed $option = null): string
    {
        // Attempt to use the order's site first, particularly when used in a queue
        $currentSite = Craft::$app->getSites()->getCurrentSite();

        if ($order = $code->getOrder()) {
            if ($order->getOrderSite()) {
                $currentSite = $order->getOrderSite();
            }
        }

        return UrlHelper::actionUrl('gift-voucher/downloads/pdf', array_filter([
            'codeUid' => $code->uid ?? null,
            'option' => $option ?? null,
            'site' => $currentSite->handle,
        ]));
    }

    public function renderPdf(array $codes, ?Order $order = null, ?LineItem $lineItem = null, mixed $option = '', mixed $templatePath = null): string
    {
        $settings = GiftVoucher::$plugin->getSettings();
        $format = null;

        $request = Craft::$app->getRequest();

        if (!$request->getIsConsoleRequest()) {
            $format = $request->getParam('format');
        }

        if (!$templatePath) {
            $templatePath = $settings->voucherCodesPdfPath;
        }

        if (!$codes && $order) {
            $codesQuery = Code::find()
                ->orderId($order->id);

            if ($lineItem) {
                $codesQuery->lineItemId = $lineItem->id;
            }

            $codes = $codesQuery->all();
        }

        $variables = compact('order', 'codes', 'lineItem', 'option');

        // Trigger a 'beforeRenderPdf' event
        $event = new PdfEvent([
            'order' => $order,
            'option' => $option,
            'template' => $templatePath,
            'variables' => $variables,
        ]);
        $this->trigger(self::EVENT_BEFORE_RENDER_PDF, $event);

        if ($event->pdf !== null) {
            return $event->pdf;
        }

        $variables = $event->variables;
        $variables['order'] = $event->order;
        $variables['option'] = $event->option;

        // Set Craft to the site template mode
        $view = Craft::$app->getView();
        $oldTemplateMode = $view->getTemplateMode();
        $view->setTemplateMode(View::TEMPLATE_MODE_SITE);

        if (!$event->template || !$view->doesTemplateExist($event->template)) {
            // Restore the original template mode
            $view->setTemplateMode($oldTemplateMode);

            throw new Exception('PDF template file does not exist.');
        }

        try {
            $html = $view->renderTemplate($event->template, $variables);
        } catch (\Exception $e) {
            GiftVoucher::error('An error occurred while generating this PDF: ' . $e->getMessage());

            if ($order) {
                GiftVoucher::error('Voucher PDF render error. Order number: ' . $order->getShortNumber() . '. ' . $e->getMessage());
            }

            if ($codes) {
                GiftVoucher::error('Voucher PDF render error. Code ID: ' . ($codes[0]->id ?? 'unknown') . '. ' . $e->getMessage());
            }

            // Set the pdf html to the render error.
            Craft::$app->getErrorHandler()->logException($e);
            $html = Craft::t('gift-voucher', 'An error occurred while generating this PDF.');
        }

        // Restore the original template mode
        $view->setTemplateMode($oldTemplateMode);

        $dompdf = new Dompdf();

        // Set the config options
        $tempPath = Craft::$app->getPath()->getTempPath();
        $dompdfTempDir = $tempPath . DIRECTORY_SEPARATOR . 'gift_voucher_dompdf';
        $dompdfFontCache = $tempPath . DIRECTORY_SEPARATOR . 'gift_voucher_dompdf';
        $dompdfLogFile = $tempPath . DIRECTORY_SEPARATOR . 'gift_voucher_dompdf.htm';

        // Ensure directories are created
        FileHelper::createDirectory($dompdfTempDir);
        FileHelper::createDirectory($dompdfFontCache);

        if (!FileHelper::isWritable($dompdfLogFile)) {
            throw new ErrorException("Unable to write to file: $dompdfLogFile");
        }

        if (!FileHelper::isWritable($dompdfFontCache)) {
            throw new ErrorException("Unable to write to folder: $dompdfFontCache");
        }

        if (!FileHelper::isWritable($dompdfTempDir)) {
            throw new ErrorException("Unable to write to folder: $dompdfTempDir");
        }

        $isRemoteEnabled = $settings->pdfAllowRemoteImages;

        $options = new Options();
        $defaultFontDir = $options->getFontDir();
        $options->setTempDir($dompdfTempDir);
        $options->setFontCache($dompdfFontCache);
        $options->setLogOutputFile($dompdfLogFile);
        $options->setIsRemoteEnabled($isRemoteEnabled);

        // Set additional render options
        if ($this->hasEventHandlers(self::EVENT_MODIFY_RENDER_OPTIONS)) {
            $this->trigger(self::EVENT_MODIFY_RENDER_OPTIONS, new PdfRenderOptionsEvent([
                'options' => $options,
            ]));
        }

        // Dompdf saves a template's own fonts in its folder in `vendor`, which some hosts don't let PHP write to. Leave the
        // folder alone when it already has saved fonts, as templates can use those by name.
        if (
            $options->getFontDir() === $defaultFontDir &&
            !is_writable($defaultFontDir) &&
            !file_exists($defaultFontDir . DIRECTORY_SEPARATOR . FontMetrics::USER_FONTS_FILE)
        ) {
            $tempFontDir = $this->_getTempFontDir($dompdfTempDir);
            $options->setFontDir($tempFontDir);
            $options->setFontCache($tempFontDir);

            // Start again with these options, as Dompdf 3.1.1 to 3.1.4 lose a new font when the options are set later.
            $dompdf = new Dompdf($options);
        } else {
            $dompdf->setOptions($options);
        }

        // Paper Size and Orientation
        $pdfPaperSize = $settings->pdfPaperSize;
        $pdfPaperOrientation = $settings->pdfPaperOrientation;
        $dompdf->setPaper($pdfPaperSize, $pdfPaperOrientation);

        $dompdf->loadHtml($html);

        if ($format === 'plain') {
            return $html;
        }

        $dompdf->render();

        // Trigger an 'afterRenderPdf' event
        $afterEvent = new PdfEvent([
            'order' => $event->order,
            'option' => $event->option,
            'template' => $event->template,
            'variables' => $variables,
            'pdf' => $dompdf->output(),
        ]);
        $this->trigger(self::EVENT_AFTER_RENDER_PDF, $afterEvent);

        return $afterEvent->pdf;
    }


    // Private Methods
    // =========================================================================

    /**
     * Returns a font folder that only this process uses. Dompdf saves fonts without a lock, so requests sharing a folder
     * could read each other's half-written files. It also remembers font paths until the process ends, so the folder has
     * to stay the same, and stay in place, for later PDFs.
     */
    private function _getTempFontDir(string $tempDir): string
    {
        if ($this->_tempFontDir === null) {
            $tempFontDir = $tempDir . DIRECTORY_SEPARATOR . 'fonts_' . StringHelper::randomString();
            $this->_tempFontDir = $tempFontDir;

            register_shutdown_function(static fn() => FileHelper::removeDirectory($tempFontDir));
        }

        // The temp folder could have been cleared since the last PDF
        FileHelper::createDirectory($this->_tempFontDir);

        return $this->_tempFontDir;
    }
}
