<?php
// Run with an installed Craft 5 vendor directory. No database is used: project config and the fields service are
// in-memory stand-ins, while the request is Craft's own web request class, so body params resolve as in the CP.
$vendor = getenv('GIFT_VOUCHER_TEST_VENDOR') ?: dirname(__DIR__) . '/vendor';
require $vendor . '/autoload.php';
require $vendor . '/yiisoft/yii2/Yii.php';
require $vendor . '/craftcms/cms/src/Craft.php';
require __DIR__ . '/../src/services/Codes.php';

use craft\web\Request;
use verbb\giftvoucher\services\Codes;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }

    echo $name . ": PASS\n";
}

class FixtureProjectConfig
{
    public array $data = [];
    public array $writes = [];

    public function get(string $path): mixed
    {
        return $this->data[$path] ?? null;
    }

    public function set(string $path, mixed $value): void
    {
        $this->writes[] = [$path, $value];
        $this->data[$path] = $value;
    }
}

class FixtureFields
{
    public function __construct(private Request $request)
    {
    }

    // Mirrors Craft: the layout comes from `<namespace>.fieldLayout`, and a layout without tabs has no config.
    public function assembleLayoutFromPost(?string $namespace = null): object
    {
        $config = json_decode((string)$this->request->getBodyParam("{$namespace}.fieldLayout"), true) ?: [];

        return new class($config) {
            public function __construct(private array $config)
            {
            }

            public function getConfig(): ?array
            {
                return empty($this->config['tabs']) ? null : $this->config;
            }
        };
    }
}

class FixtureApp
{
    public Request $request;
    public FixtureProjectConfig $projectConfig;
    public FixtureFields $fields;

    public function __construct(array $bodyParams, array $storedConfig)
    {
        // Skip Request::init(), which needs a full application, and supply the POST body directly.
        $this->request = (new ReflectionClass(Request::class))->newInstanceWithoutConstructor();
        $this->request->setBodyParams($bodyParams);
        $this->projectConfig = new FixtureProjectConfig();
        $this->projectConfig->data = $storedConfig;
        $this->fields = new FixtureFields($this->request);
    }

    public function getRequest(): Request
    {
        return $this->request;
    }

    public function getProjectConfig(): FixtureProjectConfig
    {
        return $this->projectConfig;
    }

    public function getFields(): FixtureFields
    {
        return $this->fields;
    }
}

$key = Codes::CONFIG_FIELDLAYOUT_KEY;
$layoutUid = 'f0b1d7a2-3c4e-4f5a-8b6c-7d8e9f0a1b2c';
$layoutConfig = [
    'tabs' => [
        ['name' => 'Content', 'uid' => 'b9b1d7a2-3c4e-4f5a-8b6c-7d8e9f0a1b2c', 'elements' => [['type' => 'craft\fieldlayoutelements\CustomField', 'fieldUid' => 'c8b1d7a2-3c4e-4f5a-8b6c-7d8e9f0a1b2c']]],
    ],
];
$stored = [$key => [$layoutUid => $layoutConfig]];
$codes = new Codes();

// The Emails section posts only its own settings, never `settings[fieldLayout]`.
Craft::$app = new FixtureApp(['settings' => ['attachPdfToEmails' => ['email-uid' => '']]], $stored);
$codes->saveFieldLayout();
check('Saving a section without the layout designer writes no code field layout', Craft::$app->projectConfig->writes === []);
check('Saving a section without the layout designer keeps the stored layout', Craft::$app->projectConfig->get($key) === [$layoutUid => $layoutConfig]);

Craft::$app = new FixtureApp(['settings' => ['attachPdfToEmails' => ['email-uid' => '']]], []);
$codes->saveFieldLayout();
check('Saving a section without the layout designer creates no empty layout', Craft::$app->projectConfig->writes === []);

// The General section posts the designer's layout, which is stored under the existing layout UID.
$newConfig = $layoutConfig;
$newConfig['tabs'][0]['name'] = 'Message';
Craft::$app = new FixtureApp(['settings' => ['fieldLayout' => json_encode($newConfig)]], $stored);
$codes->saveFieldLayout();
check('Saving the layout designer stores its layout', Craft::$app->projectConfig->get($key) === [$layoutUid => $newConfig]);

// Removing every tab in the designer is still an intentional deletion.
Craft::$app = new FixtureApp(['settings' => ['fieldLayout' => json_encode(['tabs' => []])]], $stored);
$codes->saveFieldLayout();
check('Saving an emptied layout designer removes the layout', Craft::$app->projectConfig->get($key) === [$layoutUid => null]);
