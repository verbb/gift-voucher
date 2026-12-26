<?php
// Runs without a Craft application. Checks which responses get the control panel's origin, using the real Yii headers and
// stand-ins for the controller and the site. It doesn't show that a browser accepts them.
$vendor = getenv('GIFT_VOUCHER_TEST_VENDOR') ?: dirname(__DIR__) . '/vendor';
require $vendor . '/autoload.php';
require $vendor . '/yiisoft/yii2/Yii.php';
require $vendor . '/craftcms/cms/src/Craft.php';
require __DIR__ . '/../src/services/Vouchers.php';

use craft\models\Site;
use verbb\giftvoucher\services\Vouchers;
use yii\base\ActionEvent;
use yii\web\HeaderCollection;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }

    echo $name . ": PASS\n";
}

const VOUCHER_PREVIEW = 'gift-voucher/vouchers-preview/preview-voucher';

function allowedOrigin(?string $origin, ?string $baseCpUrl = null, ?string $previewAction = VOUCHER_PREVIEW, string $actionId = 'preview', string $current = '*'): ?string
{
    $site = static fn(?string $url): Site => new class ($url) extends Site {
        public function __construct(private ?string $url)
        {
        }

        public function getBaseUrl(bool $parse = true): ?string
        {
            return $this->url;
        }
    };

    Craft::$app = new class ($baseCpUrl, [$site('https://one.test/'), $site('https://two.test:8443/nl/'), $site('http://three.test/'), $site('https://FOUR.test:443/'), $site('/'), $site(null)]) {
        public function __construct(public ?string $baseCpUrl, private array $sites)
        {
        }

        public function getConfig(): static
        {
            return $this;
        }

        public function getGeneral(): static
        {
            return $this;
        }

        public function getSites(): static
        {
            return $this;
        }

        public function getAllSites(): array
        {
            return $this->sites;
        }
    };

    $headers = new HeaderCollection();
    $headers->set('Access-Control-Allow-Origin', $current);
    $controller = (object)[
        'actionParams' => ['previewAction' => $previewAction, 'userId' => 1],
        'request' => new class ($origin) {
            public function __construct(private ?string $origin)
            {
            }

            public function getOrigin(): ?string
            {
                return $this->origin;
            }
        },
        'response' => new class ($headers) {
            public function __construct(private HeaderCollection $headers)
            {
            }

            public function getHeaders(): HeaderCollection
            {
                return $this->headers;
            }
        },
    ];

    $event = (new ReflectionClass(ActionEvent::class))->newInstanceWithoutConstructor();
    $event->sender = $controller;
    $event->action = (object)['id' => $actionId];
    (new Vouchers())->handleAfterLivePreviewAction($event);

    return $headers->get('Access-Control-Allow-Origin');
}

check('A voucher preview allows the control panel on another site’s domain', allowedOrigin('https://one.test') === 'https://one.test');
check('A port is part of the origin', allowedOrigin('https://two.test:8443') === 'https://two.test:8443' && allowedOrigin('https://two.test') === '*');
check('A control panel with its own URL is the only origin allowed', allowedOrigin('https://cp.test', 'https://cp.test/') === 'https://cp.test' && allowedOrigin('https://one.test', 'https://cp.test/') === '*');
check('A site set to HTTP allows its control panel on HTTPS', allowedOrigin('https://three.test') === 'https://three.test' && allowedOrigin('http://three.test') === 'http://three.test');
check('A control panel URL set to HTTP allows HTTPS', allowedOrigin('https://cp.test', 'http://cp.test/') === 'https://cp.test' && allowedOrigin('https://cp.test', 'http://CP.test:80/') === 'https://cp.test');
check('Capitals and a default port in the setting don’t matter', allowedOrigin('https://four.test') === 'https://four.test');
check('Another port on an allowed domain isn’t named', allowedOrigin('https://three.test:8443') === '*');
check('Another origin isn’t named', allowedOrigin('https://elsewhere.test') === '*' && allowedOrigin('null') === '*');
check('A request without an origin is left alone', allowedOrigin(null) === '*');
check('Another plugin’s preview is left alone', allowedOrigin('https://one.test', previewAction: 'other-plugin/preview') === '*' && allowedOrigin('https://one.test', previewAction: null) === '*');
check('Craft’s other Live Preview action is left alone', allowedOrigin('https://one.test', actionId: 'create-token') === '*');
check('A header the site has set is left alone', allowedOrigin('https://one.test', current: 'https://two.test:8443') === 'https://two.test:8443');

echo "Live preview origin fixture complete.\n";
