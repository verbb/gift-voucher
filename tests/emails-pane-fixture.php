<?php
// Run against a development Craft application with Commerce and Gift Voucher installed.
// Renders Settings › Emails and compares it with every store's emails. Use a site with two stores to cover the multi-store
// listing. A site without a Commerce email gets one, which is rolled back.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
if (!$craftPath) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT for a development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\commerce\Plugin as Commerce;
use craft\commerce\models\Email;
use craft\web\View;
use verbb\giftvoucher\GiftVoucher;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }
    echo $name . ": PASS\n";
}

$commerce = Commerce::getInstance();
$getEmails = static function() use ($commerce): array {
    $emails = [];
    foreach ($commerce->getStores()->getAllStores() as $store) {
        foreach ($commerce->getEmails()->getAllEmails($store->id) as $email) {
            $emails[] = $email;
        }
    }

    return $emails;
};
$transaction = Craft::$app->getDb()->beginTransaction();
// PHP still runs this after an error, so a new email is always rolled back.
register_shutdown_function(static fn() => $transaction->getIsActive() && $transaction->rollBack());

if (!$getEmails()) {
    $email = new Email(['storeId' => $commerce->getStores()->getPrimaryStore()->id, 'name' => 'Pane & <b>fixture</b>', 'subject' => 'Fixture', 'templatePath' => 'fixture']);
    if (!$commerce->getEmails()->saveEmail($email)) {
        throw new RuntimeException(json_encode($email->getErrors()));
    }
}

$emails = $getEmails();
if (!$emails) {
    throw new RuntimeException('The site needs at least one Commerce email.');
}

$view = Craft::$app->getView();
$view->setTemplateMode(View::TEMPLATE_MODE_CP);
// The settings layout namespaces the pane's inputs under `settings`, as here.
$html = $view->namespaceInputs(fn() => $view->renderTemplate('gift-voucher/settings/_panes/emails', [
    'settings' => GiftVoucher::$plugin->getSettings(),
]), 'settings');

foreach ($emails as $email) {
    $label = "{$email->name} ({$email->getStore()->handle})";
    check("Pane has a switch for {$label}", str_contains($html, 'name="settings[attachPdfToEmails][' . $email->uid . ']"'));
    check("Pane links {$label} to its Commerce edit page", str_contains($html, 'href="' . htmlspecialchars($email->getCpEditUrl()) . '"'));
}
