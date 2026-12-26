<?php
// Run against a development Craft application with Commerce and Gift Voucher installed. Every change is rolled back.
// Checks that saving a code keeps changes made to its balance after the code was loaded, such as an order redeeming it.
$craftPath = getenv('GIFT_VOUCHER_TEST_CRAFT');
$voucherId = (int)getenv('GIFT_VOUCHER_TEST_VOUCHER_ID');

if (!$craftPath || !$voucherId) {
    throw new RuntimeException('Set GIFT_VOUCHER_TEST_CRAFT and GIFT_VOUCHER_TEST_VOUCHER_ID for a development site.');
}

require $craftPath . '/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\db\Query;
use craft\services\Elements;
use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\records\Reservation;
use yii\base\Event;

function check(string $name, bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Failed: ' . $name);
    }

    echo $name . ": PASS\n";
}

$elements = Craft::$app->getElements();
$transaction = Craft::$app->getDb()->beginTransaction();

try {
    $newCode = static function(float $amount) use ($elements, $voucherId): Code {
        $code = new Code([
            'voucherId' => $voucherId,
            'codeKey' => 'BALANCE-' . strtoupper(bin2hex(random_bytes(6))),
            'originalAmount' => $amount,
            'currentAmount' => $amount,
            'enabled' => true,
        ]);

        if (!$elements->saveElement($code)) {
            throw new RuntimeException(json_encode($code->getErrors()));
        }

        return $code;
    };
    $load = static fn(Code $code): Code => Code::find()->id($code->id)->status(null)->one();
    $balance = static fn(Code $code): float => (float)(new Query())->select('currentAmount')->from('{{%giftvoucher_codes}}')->where(['id' => $code->id])->scalar();
    // The same relative update that redeeming a code and returning its value make.
    $changeBalance = static fn(Code $code, float $change) => (fn() => $this->_updateCodeBalance($code->id, $change))->call(GiftVoucher::$plugin->getReservations());

    $code = $newCode(100);
    check('A new code stores its amount', $balance($code) === 100.0);
    $code->expiryDate = new DateTime('+1 year');
    check('Saving a new code again keeps its amount', $elements->saveElement($code) && $balance($code) === 100.0);

    // Changing the amount without anything else touching the balance stores exactly that amount.
    foreach ([150.0, 100.1, 0.0, 20.05] as $amount) {
        $code = $load($code);
        $code->currentAmount = $amount;
        check("An amount set by a developer is stored: {$amount}", $elements->saveElement($code) && $balance($code) === $amount);
    }

    $code->currentAmount = 30;
    check('A saved code can be changed again', $elements->saveElement($code) && $balance($code) === 30.0);
    check('Saving it once more doesn’t repeat the change', $elements->saveElement($code) && $balance($code) === 30.0);

    $code = $load($newCode(100));
    $changeBalance($code, -60);
    check('An unchanged amount keeps a redemption made since loading', $elements->saveElement($code) && $balance($code) === 40.0);
    check('The saved code has the stored balance', $code->currentAmount === 40.0);
    $changeBalance($code, 25);
    check('An unchanged amount keeps value returned since loading', $elements->saveElement($code) && $balance($code) === 65.0);

    $code = $load($newCode(100));
    $changeBalance($code, -60);
    $code->currentAmount += 50;
    check('A top-up is added to the balance left after a redemption', $elements->saveElement($code) && $balance($code) === 90.0 && $code->currentAmount === 90.0);

    $code = $load($newCode(100));
    $changeBalance($code, -60);
    $code->currentAmount = 0;
    check('Emptying a code never leaves a negative balance', $elements->saveElement($code) && $balance($code) === 0.0);

    // The change is applied to the balance, so an exact amount needs a code that has just been loaded.
    $code = $load($newCode(100));
    $changeBalance($code, -60);
    $code->currentAmount = 50;
    check('An amount set on a code loaded earlier applies the difference', $elements->saveElement($code) && $balance($code) === 0.0);
    $code = $load($code);
    $code->currentAmount = 50;
    check('An amount set on a code loaded again is stored exactly', $elements->saveElement($code) && $balance($code) === 50.0);

    // Craft rolls a save back when something listening to it fails, and the same code can then be saved again.
    foreach (['A failed save' => [0, 100.0, 150.0], 'A failed save after a redemption' => [-60, 40.0, 90.0]] as $name => [$change, $before, $after]) {
        $code = $load($newCode(100));

        if ($change) {
            $changeBalance($code, $change);
        }

        $code->currentAmount = 150;
        $failed = false;
        $fail = static function(): void {
            throw new RuntimeException('Fixture failure');
        };
        Event::on(Code::class, Code::EVENT_AFTER_SAVE, $fail);

        try {
            $elements->saveElement($code);
        } catch (RuntimeException $e) {
            $failed = $e->getMessage() === 'Fixture failure';
        } finally {
            Event::off(Code::class, Code::EVENT_AFTER_SAVE, $fail);
        }

        check("{$name}: the balance is unchanged", $failed && $balance($code) === $before);
        check("{$name}: saving again applies the change once", $elements->saveElement($code) && $balance($code) === $after && $code->currentAmount === $after);
        check("{$name}: a further save doesn’t repeat it", $elements->saveElement($code) && $balance($code) === $after);
    }

    // A redemption between two codes of one resave.
    $first = $newCode(100);
    $second = $newCode(100);
    $redeem = static function($event) use ($changeBalance, $second): void {
        if ($event->position === 1) {
            $changeBalance($second, -60);
        }
    };
    Event::on(Elements::class, Elements::EVENT_AFTER_RESAVE_ELEMENT, $redeem);
    $elements->resaveElements(Code::find()->id([$first->id, $second->id])->status(null)->orderBy(['elements.id' => SORT_ASC]));
    Event::off(Elements::class, Elements::EVENT_AFTER_RESAVE_ELEMENT, $redeem);
    check('Resaving codes keeps a redemption made while it runs', $balance($first) === 100.0 && $balance($second) === 40.0);

    // Value held by a checkout is compared with the balance the save would leave.
    $code = $load($newCode(100));
    $reservation = new Reservation();
    $reservation->codeId = $code->id;
    $reservation->orderNumber = bin2hex(random_bytes(16));
    $reservation->amount = 30;
    $reservation->status = 'held';
    $reservation->save(false);
    $changeBalance($code, -60);
    $code->currentAmount = 80;
    check('An amount can’t go below the value held by a checkout', !$elements->saveElement($code) && $code->hasErrors('currentAmount') && $balance($code) === 40.0);
    $code = $load($code);
    $code->currentAmount = 30;
    check('An amount can be lowered to the value held', $elements->saveElement($code) && $balance($code) === 30.0);
} finally {
    $transaction->rollBack();
}
