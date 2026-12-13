<?php
// Run against a development Craft application with Commerce and Gift Voucher installed and at least one Commerce email.
// Read-only: renders Settings › Emails and compares it with every store's emails. Use a site with two stores to cover
// the multi-store listing.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
if (!$craftPath) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT for a development site.');
}
require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\commerce\Plugin as Commerce;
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
$emails = [];
foreach ($commerce->getStores()->getAllStores() as $store) {
    foreach ($commerce->getEmails()->getAllEmails($store->id) as $email) {
        $emails[] = $email;
    }
}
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
