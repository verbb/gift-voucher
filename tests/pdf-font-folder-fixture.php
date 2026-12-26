<?php
// Runs without a Craft install, using the Dompdf in GIFT_VOUCHER_TEST_VENDOR. Renders voucher PDFs with a custom font while
// PHP can't write to Dompdf's font folder. That folder is a copy, so `vendor` is never changed. Dompdf remembers fonts until
// the process ends, so each case is this file, run again with `render`.
namespace yii\base {
    class Component
    {
        private array $handlers = [];

        public function on(string $name, callable $handler): void
        {
            $this->handlers[$name][] = $handler;
        }

        public function hasEventHandlers(string $name): bool
        {
            return isset($this->handlers[$name]);
        }

        public function trigger(string $name, object $event): void
        {
            foreach ($this->handlers[$name] ?? [] as $handler) {
                $handler($event);
            }
        }
    }

    class ErrorException extends \Exception
    {
    }

    class Exception extends \Exception
    {
    }
}

namespace craft\helpers {
    class FileHelper
    {
        public static function createDirectory(string $path): void
        {
            if (!is_dir($path)) {
                mkdir($path, 0775, true);
            }
        }

        public static function isWritable(string $path): bool
        {
            return is_writable(file_exists($path) ? $path : dirname($path));
        }

        public static function removeDirectory(string $path): void
        {
            if (!is_dir($path)) {
                return;
            }

            foreach (array_diff(scandir($path), ['.', '..']) as $name) {
                is_dir("$path/$name") ? self::removeDirectory("$path/$name") : unlink("$path/$name");
            }

            rmdir($path);
        }
    }

    class StringHelper
    {
        public static function randomString(): string
        {
            return bin2hex(random_bytes(18));
        }
    }
}

namespace craft\web {
    class View
    {
        public const TEMPLATE_MODE_SITE = 'site';
    }
}

namespace verbb\giftvoucher {
    class GiftVoucher
    {
        public static mixed $plugin = null;

        public static function error(string $message): void
        {
        }
    }
}

namespace verbb\giftvoucher\events {
    class PdfEvent
    {
        public mixed $order = null;
        public mixed $option = null;
        public mixed $template = null;
        public array $variables = [];
        public ?string $pdf = null;

        public function __construct(array $config = [])
        {
            foreach ($config as $name => $value) {
                $this->$name = $value;
            }
        }
    }

    class PdfRenderOptionsEvent
    {
        public \Dompdf\Options $options;

        public function __construct(array $config = [])
        {
            $this->options = $config['options'];
        }
    }
}

namespace {
    use craft\helpers\FileHelper;
    use verbb\giftvoucher\events\PdfRenderOptionsEvent;
    use verbb\giftvoucher\GiftVoucher;
    use verbb\giftvoucher\services\Pdf;

    class Craft
    {
        public static mixed $app = null;

        public static function t(string $category, string $message): string
        {
            return $message;
        }
    }

    class FixtureApp
    {
        public function __construct(private string $tempPath, private array $templates)
        {
        }

        public function getRequest(): static
        {
            return $this;
        }

        public function getView(): static
        {
            return $this;
        }

        public function getPath(): static
        {
            return $this;
        }

        public function getIsConsoleRequest(): bool
        {
            return true;
        }

        public function getTempPath(): string
        {
            return $this->tempPath;
        }

        public function getTemplateMode(): string
        {
            return 'cp';
        }

        public function setTemplateMode(string $mode): void
        {
        }

        public function doesTemplateExist(string $template): bool
        {
            return isset($this->templates[$template]);
        }

        public function renderTemplate(string $template): string
        {
            return $this->templates[$template];
        }
    }

    class FixturePlugin
    {
        public function getSettings(): object
        {
            return (object)[
                'voucherCodesPdfPath' => 'built-in',
                'pdfAllowRemoteImages' => false,
                'pdfPaperSize' => 'letter',
                'pdfPaperOrientation' => 'portrait',
            ];
        }
    }

    $vendor = getenv('GIFT_VOUCHER_TEST_VENDOR') ?: dirname(__DIR__) . '/vendor';

    // The process for one case. Renders each template in turn and prints the fonts in each PDF, or the error.
    if (($argv[1] ?? null) === 'render') {
        // Craft's level in dev mode. It's set before anything loads, as PHP 8.4 and later report deprecations while loading files.
        error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

        [, , $work, $temp, $templates, $event] = $argv + [5 => ''];
        $dompdf = "$work/dompdf";
        $prefixes = ['Dompdf\\' => ["$dompdf/src"]] + require $vendor . '/composer/autoload_psr4.php';

        spl_autoload_register(static function(string $class) use ($prefixes): void {
            foreach (['Dompdf\\', 'FontLib\\', 'Svg\\', 'Masterminds\\', 'Sabberworm\\CSS\\'] as $prefix) {
                foreach (str_starts_with($class, $prefix) ? $prefixes[$prefix] ?? [] : [] as $path) {
                    $file = $path . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

                    if (is_file($file)) {
                        require $file;

                        return;
                    }
                }
            }
        });
        require "$dompdf/lib/Cpdf.php";
        require __DIR__ . '/../src/services/Pdf.php';

        // Craft turns every error it reports into an exception
        set_error_handler(static function(int $severity, string $message, string $file, int $line): bool {
            if (error_reporting() & $severity) {
                throw new \ErrorException($message, 0, $severity, $file, $line);
            }

            return false;
        });

        $fontFace = "@font-face { font-family: 'Shop Font'; src: url('file://$dompdf/lib/fonts/DejaVuSerif.ttf') format('truetype'); }";
        Craft::$app = new FixtureApp($temp, [
            'built-in' => '<style>body { font-family: Helvetica, sans-serif; }</style><p>GIFT-1234</p>',
            'no-font' => '<p>GIFT-1234</p>',
            'unknown-font' => "<style>body { font-family: 'Unknown Font'; }</style><p>GIFT-1234</p>",
            'custom' => "<style>$fontFace body { font-family: 'Shop Font', sans-serif; }</style><p>GIFT-1234</p>",
            'custom-only' => "<style>$fontFace body { font-family: 'Shop Font'; }</style><p>GIFT-1234</p>",
            'by-name' => "<style>body { font-family: 'Shop Font', sans-serif; }</style><p>GIFT-1234</p>",
        ]);
        GiftVoucher::$plugin = new FixturePlugin();
        $service = new Pdf();

        if ($event) {
            $service->on(Pdf::EVENT_MODIFY_RENDER_OPTIONS, static function(PdfRenderOptionsEvent $renderEvent) use ($event, $temp): void {
                $event === 'font-folder' ? $renderEvent->options->setFontDir("$temp/site-fonts") : $renderEvent->options->setDefaultFont($event);
            });
        }

        $results = [];

        foreach (explode(',', $templates) as $template) {
            if ($template === 'clear-temp') {
                FileHelper::removeDirectory("$temp/gift_voucher_dompdf");

                continue;
            }

            if ($template === 'dev-mode-off') {
                error_reporting(error_reporting() & ~E_WARNING & ~E_NOTICE);

                continue;
            }

            try {
                preg_match_all('~/BaseFont /(?:[A-Z]{6}\+)?(\S+)~', $service->renderPdf(['code'], templatePath: $template), $matches);
                $results[] = implode(', ', array_unique($matches[1]));
            } catch (Throwable $e) {
                $results[] = $e::class . ': ' . $e->getMessage();
            }
        }

        echo json_encode($results);
        exit;
    }

    $failures = 0;

    function check(string $name, bool $condition, mixed $actual = null): void
    {
        global $failures;
        $failures += $condition ? 0 : 1;
        echo $name . ': ' . ($condition ? 'PASS' : 'FAIL ' . json_encode($actual, JSON_UNESCAPED_SLASHES)) . "\n";
    }

    $work = realpath(sys_get_temp_dir()) . '/gift-voucher-pdf-fonts-' . bin2hex(random_bytes(6));
    $fonts = "$work/dompdf/lib/fonts";
    $copy = static function(string $from, string $to) use (&$copy): void {
        mkdir($to, 0777, true);

        foreach (array_diff(scandir($from), ['.', '..']) as $name) {
            is_dir("$from/$name") ? $copy("$from/$name", "$to/$name") : copy("$from/$name", "$to/$name");
        }
    };
    $start = static fn(string $temp, string $templates, string $event = '') => popen(implode(' ', array_map('escapeshellarg', [PHP_BINARY, __FILE__, 'render', $work, $temp, $templates, $event])), 'r');
    $finish = static function($process): array {
        $output = stream_get_contents($process);
        pclose($process);

        return json_decode($output, true) ?? ['Process failed: ' . $output];
    };
    $render = static fn(string $temp, string $templates, string $event = ''): array => $finish($start($temp, $templates, $event));
    $tempFonts = static fn(string $temp): array => glob("$temp/gift_voucher_dompdf/fonts_*");

    try {
        $copy($vendor . '/dompdf/dompdf', "$work/dompdf");
        array_map('unlink', array_filter(["$fonts/installed-fonts.json"], 'is_file'));
        $temp = static function(string $name) use ($work): string {
            mkdir("$work/$name/site-fonts", 0777, true);

            return "$work/$name";
        };

        // PHP can't write to the folder, and no fonts were saved there earlier
        chmod($fonts, 0555);

        if (is_writable($fonts)) {
            throw new RuntimeException('Run this as a user that folder permissions apply to, not as root.');
        }

        $path = $temp('read-only');
        $actual = $render($path, 'custom,custom,custom-only');
        check('Read-only: a custom font is used in every PDF', $actual === ['DejaVuSerif', 'DejaVuSerif', 'DejaVuSerif'], $actual);
        $actual = $render($path, 'dev-mode-off,custom,custom,custom-only');
        check('Read-only: a custom font is used in every PDF with dev mode off', $actual === ['DejaVuSerif', 'DejaVuSerif', 'DejaVuSerif'], $actual);
        $actual = $render($path, 'custom,clear-temp,custom');
        check('Read-only: a custom font is saved again after the temp folder is cleared', $actual === ['DejaVuSerif', 'DejaVuSerif'], $actual);
        $actual = $tempFonts($path);
        check('Read-only: the saved fonts are removed when the process ends', is_dir("$path/gift_voucher_dompdf") && $actual === [], $actual);
        $processes = array_map(static fn(): mixed => $start($path, 'custom'), range(1, 6));
        $actual = array_merge(...array_map($finish, $processes));
        check('Read-only: several requests at once all use the custom font', $actual === array_fill(0, 6, 'DejaVuSerif'), $actual);
        $actual = $render($path, 'built-in,no-font,unknown-font');
        check('Read-only: built-in and default fonts are the same as before', $actual === ['Helvetica', 'Times-Roman', 'Times-Roman'], $actual);
        $actual = $render($path, 'unknown-font', 'Courier');
        check('Read-only: the event can still change the default font', $actual === ['Courier'], $actual);

        $path = $temp('read-only-event');
        $render($path, 'custom', 'font-folder');
        check('Read-only: a font folder set through the event is still used', count(glob("$path/site-fonts/shop_font_*.ttf")) === 1, glob("$path/*/*"));

        // Render errors for a temp folder that can't be written to don't change
        $path = $temp('no-temp');
        mkdir("$path/gift_voucher_dompdf");
        chmod("$path/gift_voucher_dompdf", 0555);
        $actual = $render($path, 'custom');
        check('Read-only: a temp folder that can’t be written to gives the same error', str_contains($actual[0], 'Unable to write to folder: '), $actual);
        chmod("$path/gift_voucher_dompdf", 0777);

        // PHP can write to the folder
        chmod($fonts, 0777);
        $path = $temp('writable');
        $render($path, 'custom');
        check('Writable: a custom font is saved with Dompdf’s own fonts', count(glob("$fonts/shop_font_*.ttf")) === 1 && is_file("$fonts/installed-fonts.json"), glob("$fonts/shop_font_*"));
        $actual = array_merge($render($path, 'custom-only'), $render($path, 'by-name'));
        check('Writable: a saved font is still used', $actual === ['DejaVuSerif', 'DejaVuSerif'], $actual);

        // The fonts saved above are still there, but PHP can't write to the folder any more
        chmod($fonts, 0555);
        $path = $temp('saved');
        $actual = array_merge($render($path, 'custom-only'), $render($path, 'by-name'));
        check('Read-only with saved fonts: they’re still used', $actual === ['DejaVuSerif', 'DejaVuSerif'], $actual);
    } finally {
        if (is_dir($fonts)) {
            chmod($fonts, 0777);
        }

        FileHelper::removeDirectory($work);
    }

    exit($failures ? 1 : 0);
}
