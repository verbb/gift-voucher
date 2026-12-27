<?php
namespace verbb\giftvoucher\services;

use verbb\giftvoucher\GiftVoucher;
use verbb\giftvoucher\adjusters\GiftVoucherAdjuster;
use verbb\giftvoucher\elements\Code;
use verbb\giftvoucher\models\Redemption;
use verbb\giftvoucher\records\Reservation;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\db\Table;
use craft\events\ModelEvent;
use craft\helpers\ArrayHelper;
use craft\helpers\Db;

use yii\base\Event;
use yii\db\Exception as DbException;
use yii\db\Expression;
use yii\db\Transaction;
use yii\web\ConflictHttpException;

use DateTime;
use RuntimeException;
use Throwable;
use WeakMap;

use craft\commerce\Plugin as Commerce;
use craft\commerce\base\RequestResponseInterface;
use craft\commerce\controllers\OrdersController;
use craft\commerce\db\Table as CommerceTable;
use craft\commerce\elements\Order;
use craft\commerce\events\ProcessPaymentEvent;
use craft\commerce\events\TransactionEvent;
use craft\commerce\models\OrderAdjustment;
use craft\commerce\models\Transaction as PaymentTransaction;
use craft\commerce\records\Transaction as TransactionRecord;

class Reservations extends Component
{
    // Constants
    // =========================================================================

    public const STATUS_HELD = 'held';
    public const STATUS_REVIEW = 'review';
    public const STATUS_SPENT = 'spent';
    public const STATUS_RELEASED = 'released';

    // Shown to staff on the code while a payment is with the gateway and hasn't been saved. Stored holds are compared with
    // this text, so changing it would leave the ones already marked without protection.
    public const MESSAGE_PAYMENT_STARTED = 'A payment has started and its result isn’t known yet.';


    // Properties
    // =========================================================================

    private ?WeakMap $_savedVoucherAmounts = null;
    private ?array $_unstartedHolds = null;


    // Public Methods
    // =========================================================================

    public function getActiveReservationsByCodeId(int $codeId): array
    {
        return Reservation::find()
            ->where(['codeId' => $codeId])
            ->andWhere(['status' => $this->_activeStatuses()])
            ->orderBy(['dateCreated' => SORT_ASC])
            ->all();
    }

    public function getActiveReservationById(int $reservationId): ?Reservation
    {
        return Reservation::find()
            ->where(['id' => $reservationId])
            ->andWhere(['status' => $this->_activeStatuses()])
            ->one();
    }

    /**
     * The codes an order has redeemed or still holds value on, with the amount for each. Released holds gave their
     * value back, so they aren't included.
     *
     * @return array<int, array{code: Code, amount: float}>
     */
    public function getOrderCodes(Order $order): array
    {
        if (!$order->number) {
            return [];
        }

        // Read the codes directly, so a code is included whatever its voucher's state, as the value was redeemed either way.
        $rows = (new Query())
            ->select([
                'codes.id',
                'elements.uid',
                'codes.voucherId',
                'codes.codeKey',
                'codes.lineItemId',
                'codes.orderId',
                'codes.originalAmount',
                'codes.currentAmount',
                'codes.expiryDate',
                'reservedAmount' => 'reservations.amount',
            ])
            ->from(['reservations' => '{{%giftvoucher_reservations}}'])
            ->innerJoin(['codes' => '{{%giftvoucher_codes}}'], '[[codes.id]] = [[reservations.codeId]]')
            ->innerJoin(['elements' => Table::ELEMENTS], '[[elements.id]] = [[codes.id]]')
            ->where(['reservations.orderNumber' => $order->number])
            ->andWhere(['not', ['reservations.status' => self::STATUS_RELEASED]])
            ->orderBy(['reservations.id' => SORT_ASC])
            ->all();

        return array_map(static function(array $row): array {
            $amount = (float)ArrayHelper::remove($row, 'reservedAmount');

            return ['code' => new Code($row), 'amount' => $amount];
        }, $rows);
    }

    /**
     * New copies of the voucher adjustments saved on an order whose codes have since been permanently deleted. That
     * deletes the order's reservation too, which leaves the redemption as the record of what the code paid, and the saved
     * adjustment as the record of which code it was.
     */
    public function getDeletedCodeAdjustments(Order $order): array
    {
        $redeemedAmount = $this->_getDeletedCodeRedeemedAmount($order);

        if ($redeemedAmount <= 0) {
            return [];
        }

        $adjustments = [];
        $savedAdjustments = Commerce::getInstance()->getOrderAdjustments()->getAllOrderAdjustmentsByOrderId($order->id);
        ArrayHelper::multisort($savedAdjustments, 'id');

        foreach ($savedAdjustments as $savedAdjustment) {
            $codeId = (int)($savedAdjustment->sourceSnapshot['id'] ?? 0);

            if ($savedAdjustment->type !== GiftVoucherAdjuster::ADJUSTMENT_TYPE || !$codeId || $this->_codeExists($codeId)) {
                continue;
            }

            $amount = min(round((float)$savedAdjustment->amount * -1, 2), $redeemedAmount);
            $redeemedAmount = round($redeemedAmount - $amount, 2);

            $adjustment = new OrderAdjustment();
            $adjustment->type = $savedAdjustment->type;
            $adjustment->name = $savedAdjustment->name;
            $adjustment->description = $savedAdjustment->description;
            $adjustment->orderId = $order->id;
            $adjustment->sourceSnapshot = $savedAdjustment->sourceSnapshot;
            $adjustment->amount = $amount * -1;

            $adjustments[] = $adjustment;
        }

        // An order reduced after its code was deleted uses less than it redeemed. None of that was returned, so it's
        // still there to use if the order goes back up. Vouchers are reduced from the last one, so restore it there.
        if ($adjustments) {
            $adjustment = end($adjustments);
            $adjustment->amount = round($adjustment->amount - $redeemedAmount, 2);
        }

        return $adjustments;
    }

    public function getAvailableAmount(Code $code, ?Order $order = null): float
    {
        if (!$code->id) {
            return (float)$code->currentAmount;
        }

        $heldAmount = $this->getHeldAmount($code->id);

        if ($order?->id) {
            $reservation = $this->_getOrderReservation($order, $code->id);

            if ($reservation && $this->_isActive($reservation)) {
                $heldAmount -= (float)$reservation->amount;
            }
        }

        return round((float)$code->currentAmount - $heldAmount, 2);
    }

    public function getHeldAmount(int $codeId): float
    {
        return round((float)(new Query())
            ->from('{{%giftvoucher_reservations}}')
            ->where([
                'codeId' => $codeId,
                'status' => $this->_activeStatuses(),
            ])
            ->sum('amount'), 2);
    }

    public function reserveOrder(Order $order, bool $claimPayment = false, bool $paymentTaken = false): void
    {
        if (!$order->id || !$order->number) {
            throw new RuntimeException('Gift voucher value cannot be held for an unsaved order.');
        }

        $adjustments = $this->_getVoucherAdjustments($order);
        $db = Craft::$app->getDb();
        $transaction = $db->beginTransaction(Transaction::READ_COMMITTED);

        try {
            $existingReservations = $this->_getActiveOrderReservations($order);
            $codeIds = array_unique(array_merge(array_keys($adjustments), array_keys($existingReservations)));
            sort($codeIds, SORT_NUMERIC);

            foreach ($codeIds as $codeId) {
                $this->_lockCode((int)$codeId);
            }

            // Re-read after locking so a concurrent checkout cannot pass the same balance check.
            $existingReservations = $this->_getActiveOrderReservations($order);

            if ($claimPayment && $this->_hasBlockingPaymentClaim($existingReservations)) {
                throw new RuntimeException('Another payment attempt is already using this order’s gift voucher hold.');
            }

            if ($paymentTaken) {
                $adjustments = $this->_limitDiscountsToAvailableValue($order, $adjustments);
            }

            foreach ($existingReservations as $codeId => $reservation) {
                $amount = $adjustments[$codeId]['amount'] ?? 0.0;

                if ($this->_amountsMatch((float)$reservation->amount, $amount)) {
                    continue;
                }

                $extraAmount = round($amount - (float)$reservation->amount, 2);

                if ($extraAmount > 0 && !$this->_hasEnoughBalance($this->_getUnheldAmount($codeId), $extraAmount)) {
                    throw new RuntimeException('A gift voucher no longer has enough available value for this order.');
                }

                // An earlier payment may still succeed, so starting another one never frees value. Completing the order does.
                if ($extraAmount > 0 || !$claimPayment) {
                    $this->_resizeHold($reservation, $amount);
                }
            }

            foreach ($adjustments as $codeId => $adjustment) {
                if (isset($existingReservations[$codeId])) {
                    continue;
                }

                $existingReservation = Reservation::findOne([
                    'codeId' => $codeId,
                    'orderNumber' => $order->number,
                ]);

                if ($existingReservation?->status === self::STATUS_SPENT) {
                    // An order reduced since it completed uses less than it redeemed, which the code has already covered.
                    if (!$this->_hasEnoughBalance((float)$existingReservation->amount, $adjustment['amount'])) {
                        throw new RuntimeException('A completed gift voucher redemption no longer covers its saved discount.');
                    }

                    continue;
                }

                if (!$this->_hasEnoughBalance($this->_getUnheldAmount($codeId), $adjustment['amount'])) {
                    throw new RuntimeException('A gift voucher no longer has enough available value for this order.');
                }

                $reservation = $existingReservation ?? new Reservation();

                $reservation->codeId = $codeId;
                $reservation->orderId = $order->id;
                $reservation->orderNumber = $order->number;
                $reservation->amount = $adjustment['amount'];
                $reservation->status = self::STATUS_HELD;
                $reservation->transactionHash = null;
                $reservation->message = null;
                $reservation->dateResolved = null;
                $reservation->save(false);
            }

            $transaction->commit();
        } catch (Throwable $e) {
            $transaction->rollBack();

            throw $e;
        }
    }

    public function redeemOrder(Order $order): void
    {
        $this->reserveOrder($order);

        $adjustments = $this->_getVoucherAdjustments($order);

        if (!$adjustments) {
            return;
        }

        $db = Craft::$app->getDb();
        $transaction = $db->beginTransaction(Transaction::READ_COMMITTED);

        try {
            $codeIds = array_keys($adjustments);
            sort($codeIds, SORT_NUMERIC);

            foreach ($codeIds as $codeId) {
                $this->_lockCode((int)$codeId);
            }

            $reservations = $this->_getActiveOrderReservations($order);

            foreach ($adjustments as $codeId => $adjustment) {
                $reservation = $reservations[$codeId] ?? Reservation::findOne([
                    'codeId' => $codeId,
                    'orderNumber' => $order->number,
                ]);

                if ($reservation?->status === self::STATUS_SPENT) {
                    $redemptionExists = (new Query())
                        ->from('{{%giftvoucher_redemptions}}')
                        ->where(['reservationId' => $reservation->id])
                        ->exists();

                    if ($redemptionExists && $this->_hasEnoughBalance((float)$reservation->amount, $adjustment['amount'])) {
                        continue;
                    }
                }

                if (!$reservation || !$this->_isActive($reservation) || !$this->_amountsMatch((float)$reservation->amount, $adjustment['amount'])) {
                    throw new RuntimeException('Gift voucher redemption does not match the value held for this order.');
                }

                $redemptionExists = (new Query())
                    ->from('{{%giftvoucher_redemptions}}')
                    ->where(['reservationId' => $reservation->id])
                    ->exists();

                if (!$redemptionExists) {
                    $currentAmount = (float)(new Query())
                        ->select('currentAmount')
                        ->from('{{%giftvoucher_codes}}')
                        ->where(['id' => $codeId])
                        ->scalar();

                    if (!$this->_hasEnoughBalance($currentAmount, (float)$reservation->amount)) {
                        throw new RuntimeException('A gift voucher no longer has enough balance to complete its held redemption.');
                    }

                    $this->_updateCodeBalance($codeId, (float)$reservation->amount * -1);

                    $redemption = new Redemption();
                    $redemption->reservationId = $reservation->id;
                    $redemption->codeId = $codeId;
                    $redemption->orderId = $order->id;
                    $redemption->amount = $adjustment['amount'];

                    if (!GiftVoucher::$plugin->getRedemptions()->saveRedemption($redemption)) {
                        throw new RuntimeException('Unable to save the gift voucher redemption.');
                    }
                }

                $reservation->status = self::STATUS_SPENT;
                $reservation->message = null;
                $reservation->dateResolved = Db::prepareDateForDb(new DateTime());
                $reservation->save(false);
            }

            $transaction->commit();
        } catch (Throwable $e) {
            $transaction->rollBack();

            throw $e;
        }
    }

    /**
     * Returns redeemed value a completed order no longer uses, such as after lowering a line item's quantity and
     * recalculating. Value is only ever returned. If the order goes back up, the code isn't debited again, as its
     * balance may have been spent elsewhere since.
     */
    public function returnUnusedValue(Order $order): void
    {
        $reservations = Reservation::find()
            ->where(['orderNumber' => $order->number])
            ->andWhere(['not', ['status' => self::STATUS_RELEASED]])
            ->orderBy(['codeId' => SORT_ASC])
            ->indexBy('codeId')
            ->all();

        if (!$reservations) {
            return;
        }

        // Read what was saved, as which adjustments Commerce keeps for a stale order depends on its version.
        $adjustments = $this->_getVoucherAdjustments($order, Commerce::getInstance()->getOrderAdjustments()->getAllOrderAdjustmentsByOrderId($order->id));

        // A code swapped in after completion is never debited, so returning the original's value would give it away.
        if (array_diff_key($adjustments, $reservations)) {
            return;
        }

        $db = Craft::$app->getDb();
        $transaction = $db->beginTransaction(Transaction::READ_COMMITTED);

        try {
            foreach ($reservations as $codeId => $reservation) {
                $redeemedAmount = (float)$reservation->amount;
                $usedAmount = $adjustments[$codeId]['amount'] ?? 0.0;
                $unusedAmount = round($redeemedAmount - $usedAmount, 2);

                if ($reservation->status !== self::STATUS_SPENT || $unusedAmount <= 0) {
                    continue;
                }

                $this->_lockCode((int)$codeId);

                // Saving an order already has a transaction open, so a read here can miss what another save has just
                // returned. An update always sees it, so only continue if the redeemed amount hasn't changed.
                $updated = Reservation::updateAll(['amount' => $usedAmount], [
                    'id' => $reservation->id,
                    'status' => self::STATUS_SPENT,
                    'amount' => $reservation->amount,
                ]);

                if (!$updated) {
                    continue;
                }

                $this->_updateCodeBalance((int)$codeId, $unusedAmount);
                $this->_reduceRedemptions((int)$codeId, $order, $unusedAmount);

                GiftVoucher::info('Returned {amount} to gift voucher code {codeId} from order {orderId}.', [
                    'amount' => $unusedAmount,
                    'codeId' => $codeId,
                    'orderId' => $order->id,
                ]);
            }

            $transaction->commit();
        } catch (Throwable $e) {
            $transaction->rollBack();

            throw $e;
        }
    }

    public function releaseReservation(int $reservationId, string $message): bool
    {
        $reservation = Reservation::findOne($reservationId);

        if (!$reservation || !$this->_isActive($reservation)) {
            return false;
        }

        $db = Craft::$app->getDb();
        $transaction = $db->beginTransaction(Transaction::READ_COMMITTED);

        try {
            $this->_lockCode((int)$reservation->codeId);
            $reservation->refresh();

            if (!$this->_isActive($reservation)) {
                $transaction->rollBack();

                return false;
            }

            $reservation->status = self::STATUS_RELEASED;
            $reservation->message = $message;
            $reservation->dateResolved = Db::prepareDateForDb(new DateTime());
            $reservation->save(false);

            $transaction->commit();

            return true;
        } catch (Throwable $e) {
            $transaction->rollBack();

            throw $e;
        }
    }

    public function handleBeforeProcessPayment(ProcessPaymentEvent $event): void
    {
        // Commerce stops here without contacting the gateway, so there would be no result to release the hold.
        if (!$event->isValid) {
            return;
        }

        try {
            // An earlier payment in this request can have stopped before it reached the gateway.
            $this->_releaseUnstartedHolds($event->order->number);

            // Claim a new hold atomically so two gateway requests cannot overlap before Commerce persists either transaction.
            $this->reserveOrder($event->order, true);
            $this->_trackUnstartedHolds($event->order);
        } catch (Throwable $e) {
            $event->order->addError('giftVoucher', Craft::t('gift-voucher', 'Unable to reserve the applied gift voucher value. Please review the order and try again.'));
            $event->isValid = false;

            GiftVoucher::error('Unable to hold gift voucher value for order {id}: {message}', [
                'id' => $event->order->id,
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function handleBeforeContactGateway(TransactionEvent $event): void
    {
        // From here the payment's result can be unknown, so its hold has to stay until that's settled.
        if (!$event->transaction->parentId && ($order = $event->transaction->getOrder())) {
            unset($this->_unstartedHolds[$order->number]);
        }
    }

    public function handleAfterProcessPayment(ProcessPaymentEvent $event): void
    {
        $this->_recordTransaction($event->order, $event->transaction->hash ?? null);

        if ($this->_isDefinitiveFailure($event->response)) {
            $this->_resolveDeclinedPayment($event->order, $event->transaction, 'Payment was declined before completion.');
        }
    }

    /**
     * Kept so custom code that calls or registers it doesn't fail. Commerce saves a declined off-site payment before its
     * after-complete event, so `handleAfterSaveTransaction()` has already released the value and there's nothing left to do.
     *
     * @deprecated in 4.3.0. Declined off-site payments are handled by `handleAfterSaveTransaction()`.
     */
    public function handleAfterCompletePayment(TransactionEvent $event): void
    {
    }

    public function handleAfterCreateTransaction(TransactionEvent $event): void
    {
        // The result of an off-site payment, a capture and a refund all have a parent.
        if ($event->transaction->parentId || !($order = $event->transaction->getOrder())) {
            return;
        }

        // Commerce is about to contact the gateway, and only saves the payment once it answers. An earlier payment can be
        // declined before then, which mustn't release the value this one is using.
        foreach ($this->_getActiveOrderReservations($order) as $reservation) {
            Reservation::updateAll(['message' => self::MESSAGE_PAYMENT_STARTED], [
                'id' => $reservation->id,
                'status' => self::STATUS_HELD,
            ]);
        }
    }

    public function handleAfterSaveTransaction(TransactionEvent $event): void
    {
        $transaction = $event->transaction;
        $order = $transaction->getOrder();

        if ($transaction->status === TransactionRecord::STATUS_FAILED) {
            // Commerce saves this when the customer returns from a declined off-site payment. Some gateways save it from a webhook
            // instead, and the customer may never return to the site.
            if ($payment = $this->_getDeclinedOffSitePayment($transaction)) {
                $this->_resolveDeclinedPayment($order, $payment, 'Off-site payment was declined before completion.');

                return;
            }

            $this->_markOrderForReview($order, $transaction->hash, $transaction->message);

            return;
        }

        $this->_recordTransaction($order, $transaction->hash, !$transaction->parentId);
    }

    public function handleBeforeCompleteOrder(Event $event): void
    {
        /** @var Order $order */
        $order = $event->sender;
        $this->_checkHoldsForStaff($order);

        // A customer can change their cart while an off-site payment is open. Once they've been charged, the order has to
        // complete, so its holds are fitted to it. Refusing would leave them without an order.
        $this->reserveOrder($order, false, $this->_hasAcceptedPayment($order));
    }

    public function handleBeforeSaveOrder(ModelEvent $event): void
    {
        /** @var Order $order */
        $order = $event->sender;

        if (!$order->id || !$order->isCompleted) {
            return;
        }

        $this->_savedVoucherAmounts ??= new WeakMap();

        // An event listener can save the same order again partway through, which mustn't replace the original amounts.
        if (!isset($this->_savedVoucherAmounts[$order])) {
            $this->_savedVoucherAmounts[$order] = $this->_getSavedVoucherAmounts($order);
        }

        $this->_limitVouchersToRedeemedValue($order);
    }

    public function handleAfterSaveOrder(ModelEvent $event): void
    {
        /** @var Order $order */
        $order = $event->sender;
        $previousAmounts = $this->_savedVoucherAmounts[$order] ?? null;

        if ($previousAmounts === null) {
            return;
        }

        $this->_savedVoucherAmounts[$order] = $this->_getSavedVoucherAmounts($order);

        // Only act when this save replaced the vouchers. Recalculating before 4.2.0 dropped them from the order, and an
        // unrelated change to one of those orders (such as its status) shouldn't return everything it redeemed.
        if ($this->_savedVoucherAmounts[$order] === $previousAmounts) {
            return;
        }

        try {
            $this->returnUnusedValue($order);
        } catch (DbException $e) {
            // A deadlock ends the transaction the order is being saved in, so the save can't continue.
            throw $e;
        } catch (Throwable $e) {
            GiftVoucher::error('Unable to return unused gift voucher value for order {id}: {message}', [
                'id' => $order->id,
                'message' => $e->getMessage(),
            ]);
        }
    }


    // Private Methods
    // =========================================================================

    /**
     * Remembers the holds a payment has just placed, until Commerce is about to contact the gateway. Commerce has no event
     * for a payment that stops before then, so any that are left when the request ends are released.
     */
    private function _trackUnstartedHolds(Order $order): void
    {
        if ($this->_unstartedHolds === null) {
            $this->_unstartedHolds = [];

            // This also runs after an exception, which skips Craft's own end of request events.
            register_shutdown_function(function(): void {
                foreach (array_keys($this->_unstartedHolds) as $orderNumber) {
                    try {
                        $this->_releaseUnstartedHolds((string)$orderNumber);
                    } catch (Throwable $e) {
                        GiftVoucher::error('Unable to release the gift voucher value held for order {number}: {message}', [
                            'number' => $orderNumber,
                            'message' => $e->getMessage(),
                        ]);
                    }
                }
            });
        }

        // A hold that already has a hash belongs to an earlier payment, which may still succeed.
        foreach ($this->_getActiveOrderReservations($order) as $reservation) {
            if (!$reservation->transactionHash) {
                $this->_unstartedHolds[$order->number][] = (int)$reservation->id;
            }
        }
    }

    private function _releaseUnstartedHolds(string $orderNumber): void
    {
        $reservationIds = $this->_unstartedHolds[$orderNumber] ?? [];
        unset($this->_unstartedHolds[$orderNumber]);

        if (!$reservationIds) {
            return;
        }

        // A free order completes without a gateway. If redeeming its voucher then fails, staff retry it from this hold.
        $isCompleted = (new Query())
            ->from(CommerceTable::ORDERS)
            ->where(['number' => $orderNumber, 'isCompleted' => true])
            ->exists();

        if ($isCompleted) {
            return;
        }

        Reservation::updateAll([
            'status' => self::STATUS_RELEASED,
            'message' => 'The payment stopped before it reached the gateway.',
            'dateResolved' => Db::prepareDateForDb(new DateTime()),
        ], [
            'id' => $reservationIds,
            'status' => self::STATUS_HELD,
            'transactionHash' => null,
        ]);
    }

    private function _getSavedVoucherAmounts(Order $order): array
    {
        // Recalculating always creates new adjustments, so their IDs change even when the amounts don't.
        return (new Query())
            ->select(['id', 'amount'])
            ->from(CommerceTable::ORDERADJUSTMENTS)
            ->where(['orderId' => $order->id, 'type' => GiftVoucherAdjuster::ADJUSTMENT_TYPE])
            ->orderBy(['id' => SORT_ASC])
            ->pairs();
    }

    /**
     * Lowers a completed order's vouchers to what their codes were charged. An order page opened before some value was
     * returned still has the old amount, and so does a payment that was already open. Commerce works out the order's
     * totals later in the save, so the difference shows as owing.
     */
    private function _limitVouchersToRedeemedValue(Order $order): void
    {
        $amounts = $this->_getVoucherAmounts($order->getAdjustments());

        if (!$amounts) {
            return;
        }

        // A hold that hasn't been redeemed yet still has to match its voucher, so this leaves those alone.
        $redeemedAmounts = (new Query())
            ->select(['codeId', 'amount'])
            ->from('{{%giftvoucher_reservations}}')
            ->where(['orderNumber' => $order->number, 'codeId' => array_keys($amounts), 'status' => self::STATUS_SPENT])
            ->pairs();
        $savedAmounts = null;
        $lowered = false;

        foreach ($redeemedAmounts as $codeId => $redeemedAmount) {
            $excessAmount = round($amounts[$codeId] - (float)$redeemedAmount, 2);

            if ($excessAmount <= 0) {
                continue;
            }

            // An unrelated change to an order that was already saved like this shouldn't make it unpaid.
            $savedAmounts ??= $this->_getVoucherAmounts(Commerce::getInstance()->getOrderAdjustments()->getAllOrderAdjustmentsByOrderId($order->id));

            if ($this->_hasEnoughBalance($savedAmounts[$codeId] ?? 0.0, $amounts[$codeId])) {
                continue;
            }

            $this->_lowerVoucher($order, (int)$codeId, $excessAmount);
            $lowered = true;

            GiftVoucher::info('Lowered the voucher from code {codeId} on completed order {orderId} from {amount} to {redeemedAmount}, which is what the code was charged.', [
                'codeId' => $codeId,
                'orderId' => $order->id,
                'amount' => $amounts[$codeId],
                'redeemedAmount' => $redeemedAmount,
            ]);
        }

        if ($lowered) {
            $this->_clearNewPaidDates($order);
        }
    }

    /**
     * The voucher amount for each code in a set of adjustments, whether or not the code still exists or its key is masked.
     */
    private function _getVoucherAmounts(array $adjustments): array
    {
        $amounts = [];

        foreach ($adjustments as $adjustment) {
            if ($adjustment->type === GiftVoucherAdjuster::ADJUSTMENT_TYPE) {
                $codeId = (int)($adjustment->sourceSnapshot['id'] ?? 0);
                $amounts[$codeId] = round(($amounts[$codeId] ?? 0.0) - (float)$adjustment->amount, 2);
            }
        }

        return $amounts;
    }

    private function _lowerVoucher(Order $order, int $codeId, float $reduction): void
    {
        foreach ($order->getAdjustments() as $adjustment) {
            if ($adjustment->type !== GiftVoucherAdjuster::ADJUSTMENT_TYPE || (int)($adjustment->sourceSnapshot['id'] ?? 0) !== $codeId) {
                continue;
            }

            $adjustmentReduction = min($reduction, round((float)$adjustment->amount * -1, 2));
            $adjustment->amount = round((float)$adjustment->amount + $adjustmentReduction, 2);
            $reduction = round($reduction - $adjustmentReduction, 2);
        }
    }

    /**
     * Commerce sets these just before saving an order it has taken a payment for, when the larger voucher still covered
     * the difference. When staff save an order, any it already had are kept, as Commerce does.
     */
    private function _clearNewPaidDates(Order $order): void
    {
        $dates = $order->hasOutstandingBalance() ? ['datePaid', 'dateFirstPaid'] : [];

        if ($order->getTotalAuthorized() < $order->getTotalPrice()) {
            $dates[] = 'dateAuthorized';
        }

        $savedOrder = (new Query())->from(CommerceTable::ORDERS)->where(['id' => $order->id])->one();

        // After a payment or refund, Commerce also clears any the order already had, apart from when it was first paid.
        $paidAmountChanged = !$this->_amountsMatch((float)$savedOrder['totalPaid'], $order->getTotalPaid());

        foreach ($dates as $date) {
            $isKept = !empty($savedOrder[$date]) && (!$paidAmountChanged || $date === 'dateFirstPaid');

            // `dateFirstPaid` was added in Commerce 5.5.0
            if (!$isKept && property_exists($order, $date)) {
                $order->$date = null;
            }
        }
    }

    private function _reduceRedemptions(int $codeId, Order $order, float $amount): void
    {
        $redemptionsService = GiftVoucher::$plugin->getRedemptions();

        // Orders from before 4.0.20 can have several redemptions for one code, sharing a single reservation.
        $redemptionIds = (new Query())
            ->select(['id'])
            ->from('{{%giftvoucher_redemptions}}')
            ->where(['codeId' => $codeId, 'orderId' => $order->id])
            ->orderBy(['id' => SORT_ASC])
            ->column();

        foreach ($redemptionIds as $redemptionId) {
            $redemption = $redemptionsService->getRedemptionById((int)$redemptionId);
            $reduction = min($amount, (float)$redemption->amount);

            if ($reduction <= 0) {
                continue;
            }

            $redemption->amount = round($redemption->amount - $reduction, 2);

            if (!$redemptionsService->saveRedemption($redemption)) {
                throw new RuntimeException('Unable to update the gift voucher redemption.');
            }

            $amount = round($amount - $reduction, 2);
        }

        if ($amount > 0) {
            throw new RuntimeException('The gift voucher redemptions for this order don’t cover the value being returned.');
        }
    }

    private function _codeExists(int $codeId): bool
    {
        return (new Query())
            ->from('{{%giftvoucher_codes}}')
            ->where(['id' => $codeId])
            ->exists();
    }

    private function _getDeletedCodeRedeemedAmount(Order $order): float
    {
        if (!$order->id || !$order->isCompleted) {
            return 0;
        }

        // Permanently deleting a code clears it from its redemptions, but keeps them.
        return round((float)(new Query())
            ->from('{{%giftvoucher_redemptions}}')
            ->where(['orderId' => $order->id, 'codeId' => null])
            ->sum('amount'), 2);
    }

    private function _getVoucherAdjustments(Order $order, ?array $orderAdjustments = null): array
    {
        $adjustments = [];
        $deletedCodeAmount = 0.0;

        foreach ($orderAdjustments ?? $order->getAdjustments() as $adjustment) {
            if ($adjustment->type !== GiftVoucherAdjuster::ADJUSTMENT_TYPE) {
                continue;
            }

            $snapshot = $adjustment->sourceSnapshot;
            $codeId = filter_var($snapshot['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $codeKey = $snapshot['codeKey'] ?? null;
            $amount = round((float)$adjustment->amount * -1, 2);

            if (!$codeId || !is_string($codeKey) || $codeKey === '' || $amount < 0) {
                throw new RuntimeException('A saved gift voucher adjustment is missing its code identity or amount.');
            }

            $storedCodeKey = (new Query())
                ->select('codeKey')
                ->from('{{%giftvoucher_codes}}')
                ->where(['id' => $codeId])
                ->scalar();

            // A completed order's code can have been permanently deleted since, which leaves nothing to hold or return.
            if ($storedCodeKey === false && $order->isCompleted) {
                $deletedCodeAmount = round($deletedCodeAmount + $amount, 2);

                continue;
            }

            if (!is_string($storedCodeKey) || !hash_equals($storedCodeKey, $codeKey)) {
                throw new RuntimeException('A saved gift voucher adjustment no longer matches its code.');
            }

            // Additional vouchers can have a zero adjustment once the order is fully covered.
            // They do not consume value and must not create a reservation or redemption.
            if ($amount === 0.0) {
                continue;
            }

            $adjustments[$codeId] ??= [
                'amount' => 0.0,
                'codeKey' => $codeKey,
            ];
            $adjustments[$codeId]['amount'] = round($adjustments[$codeId]['amount'] + $amount, 2);
        }

        if ($deletedCodeAmount > 0 && !$this->_hasEnoughBalance($this->_getDeletedCodeRedeemedAmount($order), $deletedCodeAmount)) {
            throw new RuntimeException('A saved gift voucher adjustment belongs to a deleted code that didn’t redeem it.');
        }

        return $adjustments;
    }

    /**
     * Saving a cart in the control panel can drop a voucher whose code is only in the customer's session. Completing it would
     * then release the hold and charge full price, although the customer's payment is still open or was already taken.
     * Commerce's order page doesn't catch errors, but Craft shows staff this exception's message.
     */
    private function _checkHoldsForStaff(Order $order): void
    {
        $controller = Craft::$app->controller;

        // Only for Mark as completed. Payments, webhooks and the console never run this action.
        if (!$controller instanceof OrdersController || $controller->action?->id !== 'save') {
            return;
        }

        // Completing an order fits its holds to their discounts, so only a voucher it has lost and still needs matters.
        if (!$order->hasOutstandingBalance()) {
            return;
        }

        $codeIds = $this->_getVoucherCodeIds($order);

        // A hold without a transaction or this message was never used by a payment that reached the gateway.
        $holds = array_filter($this->_getActiveOrderReservations($order), static fn(Reservation $reservation): bool => !in_array((int)$reservation->codeId, $codeIds, true) && ($reservation->transactionHash || $reservation->message === self::MESSAGE_PAYMENT_STARTED));

        if (!$holds) {
            return;
        }

        $codeMasking = GiftVoucher::$plugin->getCodeMasking();
        $canManageCodes = $codeMasking->canViewCodes();
        $codeKeys = array_map(static fn(Reservation $reservation): string => $canManageCodes ? $reservation->code->codeKey : $codeMasking->maskCode($reservation->code->codeKey), $holds);
        $params = ['codes' => implode(', ', $codeKeys)];

        // Releasing a hold needs the same permission as seeing its code.
        throw new ConflictHttpException($canManageCodes
            ? Craft::t('gift-voucher', 'This order can’t be completed yet. It has gift voucher value on hold ({codes}) that no longer matches its discount. Check the order’s transactions first, as a payment may have been taken or may still go through. Then add the code to the order again if it’s missing, or release the hold from the code’s page, and try again.', $params)
            : Craft::t('gift-voucher', 'This order can’t be completed yet. It has gift voucher value on hold ({codes}) that no longer matches its discount. Check the order’s transactions first, as a payment may have been taken or may still go through. Then add the code to the order again if it’s missing, or ask someone who can manage gift voucher codes to release the hold, and try again.', $params));
    }

    /**
     * Every code with a voucher adjustment on the order, including one the order no longer needs, whose discount is zero.
     */
    private function _getVoucherCodeIds(Order $order): array
    {
        $codeIds = [];

        foreach ($order->getAdjustments() as $adjustment) {
            if ($adjustment->type === GiftVoucherAdjuster::ADJUSTMENT_TYPE) {
                $codeIds[] = (int)($adjustment->sourceSnapshot['id'] ?? 0);
            }
        }

        return $codeIds;
    }

    private function _getActiveOrderReservations(Order $order): array
    {
        $reservations = Reservation::find()
            ->where(['orderNumber' => $order->number])
            ->andWhere(['status' => $this->_activeStatuses()])
            ->all();

        $indexed = [];

        foreach ($reservations as $reservation) {
            $indexed[(int)$reservation->codeId] = $reservation;
        }

        return $indexed;
    }

    private function _getOrderReservation(Order $order, int $codeId): ?Reservation
    {
        if (!$order->number) {
            return null;
        }

        return Reservation::findOne([
            'codeId' => $codeId,
            'orderNumber' => $order->number,
        ]);
    }

    private function _hasAcceptedPayment(Order $order): bool
    {
        // Uses what's left after any refunds, as a refunded order is no different to one that was never paid.
        if ($order->getTotalPaid() > 0 || $order->getTotalAuthorized() > 0) {
            return true;
        }

        // Commerce also completes an order when the gateway is still processing its payment.
        return (new Query())
            ->from(CommerceTable::TRANSACTIONS)
            ->where([
                'orderId' => $order->id,
                'type' => [TransactionRecord::TYPE_PURCHASE, TransactionRecord::TYPE_AUTHORIZE],
                'status' => TransactionRecord::STATUS_PROCESSING,
            ])
            ->exists();
    }

    /**
     * Lowers any voucher discount that its code can no longer cover, because another order holds or has spent the rest.
     * The difference is left owing on the order, so the same value is never spent twice. Commerce can also turn a completed
     * order back into a cart, and it can't use more than it already redeemed.
     */
    private function _limitDiscountsToAvailableValue(Order $order, array $adjustments): array
    {
        $lowered = false;

        foreach ($adjustments as $codeId => $adjustment) {
            $reservation = $this->_getOrderReservation($order, $codeId);
            $ownAmount = $reservation && $reservation->status !== self::STATUS_RELEASED ? (float)$reservation->amount : 0.0;
            // Redeemed value has already left the code, and an order only redeems it once.
            $unheldAmount = $reservation?->status === self::STATUS_SPENT ? 0.0 : $this->_getUnheldAmount($codeId);
            $availableAmount = max(round($unheldAmount + $ownAmount, 2), 0.0);
            $shortfall = round($adjustment['amount'] - $availableAmount, 2);

            if ($shortfall <= 0) {
                continue;
            }

            $this->_lowerVoucher($order, (int)$codeId, $shortfall);
            $adjustments[$codeId]['amount'] = $availableAmount;
            $lowered = true;

            GiftVoucher::error('Lowered the discount from gift voucher code {codeId} on paid order {orderId} from {amount} to {availableAmount}, which is the most it can use.', [
                'codeId' => $codeId,
                'orderId' => $order->id,
                'amount' => $adjustment['amount'],
                'availableAmount' => $availableAmount,
            ]);
        }

        // Commerce may have set these just before completing the order, when its discount still covered the difference.
        if ($lowered && $order->hasOutstandingBalance()) {
            $order->datePaid = null;

            // Added in Commerce 5.5.0
            if (property_exists($order, 'dateFirstPaid')) {
                $order->dateFirstPaid = null;
            }
        }

        if ($lowered && $order->getTotalAuthorized() < $order->getTotalPrice()) {
            $order->dateAuthorized = null;
        }

        return array_filter($adjustments, static fn(array $adjustment): bool => $adjustment['amount'] > 0);
    }

    private function _getUnheldAmount(int $codeId): float
    {
        $currentAmount = (float)(new Query())
            ->select('currentAmount')
            ->from('{{%giftvoucher_codes}}')
            ->where(['id' => $codeId])
            ->scalar();

        return round($currentAmount - $this->getHeldAmount($codeId), 2);
    }

    private function _resizeHold(Reservation $reservation, float $amount): void
    {
        // Only completing an order lowers a hold. The discount can go without the customer removing their code, such as when
        // staff save a cart that keeps its codes in the customer's session, so record why the order costs more.
        if ($amount < (float)$reservation->amount) {
            GiftVoucher::info('Returned {amount} of the {heldAmount} held from gift voucher code {codeId} for order {orderId}, as its saved discount doesn’t use it.', [
                'amount' => round((float)$reservation->amount - $amount, 2),
                'heldAmount' => $reservation->amount,
                'codeId' => $reservation->codeId,
                'orderId' => $reservation->orderId,
            ]);
        }

        if ($amount > 0) {
            $reservation->amount = $amount;
        } else {
            $reservation->status = self::STATUS_RELEASED;
            $reservation->message = 'The order no longer uses this code.';
            $reservation->dateResolved = Db::prepareDateForDb(new DateTime());
        }

        $reservation->save(false);
    }

    private function _resolveDeclinedPayment(Order $order, PaymentTransaction $payment, string $message): void
    {
        $children = Commerce::getInstance()->getTransactions()->getChildrenByTransactionId($payment->id);
        $hashes = array_map(static fn(PaymentTransaction $transaction): ?string => $transaction->hash, [$payment, ...$children]);

        foreach ($this->_getActiveOrderReservations($order) as $codeId => $reservation) {
            $transaction = Craft::$app->getDb()->beginTransaction(Transaction::READ_COMMITTED);

            try {
                $this->_lockCode($codeId);

                // Another attempt may still settle, so keep the value held for it. Saving a declined card payment marked the
                // hold for review, which would block every later attempt.
                $livePayment = $this->_getOtherLivePayment($order, $payment->id);
                $values = $livePayment ? [
                    'status' => self::STATUS_HELD,
                    'transactionHash' => $livePayment->hash,
                    'message' => null,
                ] : [
                    'status' => self::STATUS_RELEASED,
                    'message' => $message,
                    'dateResolved' => Db::prepareDateForDb(new DateTime()),
                ];

                // This decline says nothing about any other payment, and one can start or be saved while this runs. Only change
                // a hold that still belongs to the declined payment, and that no payment at the gateway is using.
                Reservation::updateAll($values, [
                    'and',
                    ['id' => $reservation->id, 'status' => $this->_activeStatuses(), 'transactionHash' => $hashes],
                    ['or', ['message' => null], ['not', ['message' => self::MESSAGE_PAYMENT_STARTED]]],
                ]);

                $transaction->commit();
            } catch (Throwable $e) {
                $transaction->rollBack();

                throw $e;
            }
        }
    }

    private function _markOrderForReview(Order $order, ?string $transactionHash, ?string $message): void
    {
        // Leave a hold that already needs review as it is, so staff can still see the payment that caused it.
        Reservation::updateAll([
            'status' => self::STATUS_REVIEW,
            'transactionHash' => $transactionHash,
            'message' => $message ?: 'The payment result was ambiguous and requires review.',
        ], [
            'orderNumber' => $order->number,
            'status' => self::STATUS_HELD,
        ]);
    }

    private function _recordTransaction(Order $order, ?string $transactionHash, bool $isPayment = true): void
    {
        if (!$transactionHash) {
            return;
        }

        $values = ['transactionHash' => $transactionHash];

        // An update to an earlier payment can be saved while a new one is still with the gateway.
        if ($isPayment) {
            $values['message'] = null;
        }

        Reservation::updateAll($values, [
            'orderNumber' => $order->number,
            'status' => self::STATUS_HELD,
        ]);
    }

    private function _lockCode(int $codeId): void
    {
        Craft::$app->getDb()->createCommand()
            ->update('{{%giftvoucher_codes}}', [
                'currentAmount' => new Expression('[[currentAmount]]'),
            ], ['id' => $codeId])
            ->execute();

        $exists = (new Query())
            ->from('{{%giftvoucher_codes}}')
            ->where(['id' => $codeId])
            ->exists();

        if (!$exists) {
            throw new RuntimeException('Unable to lock the gift voucher balance.');
        }
    }

    private function _updateCodeBalance(int $codeId, float $change): void
    {
        Craft::$app->getDb()->createCommand()
            ->update('{{%giftvoucher_codes}}', [
                'currentAmount' => new Expression('[[currentAmount]] + :change', [':change' => $change]),
                'dateUpdated' => Db::prepareDateForDb(new DateTime()),
            ], ['id' => $codeId])
            ->execute();

        // Wait until the change is committed, or another request could cache the old balance again. Saving a code also locks its
        // element and then its balance, so updating the element while the balance is locked here could deadlock with a save.
        Craft::$app->getDb()->onAfterTransaction(fn() => $this->_markCodeUpdated($codeId));
    }

    /**
     * Updates the date that code queries and the control panel use, which isn't the one stored with the balance. The caches
     * are cleared even if that fails, as they have the old balance.
     */
    private function _markCodeUpdated(int $codeId): void
    {
        try {
            Db::update(Table::ELEMENTS, ['dateUpdated' => Db::prepareDateForDb(new DateTime())], ['id' => $codeId]);
        } catch (Throwable $e) {
            GiftVoucher::error('Unable to update the date of gift voucher code {id}: {message}', [
                'id' => $codeId,
                'message' => $e->getMessage(),
            ]);
        }

        $this->_clearCodeCaches($codeId);
    }

    /**
     * Clears the caches that saving a code would. The balance is already stored by now, so an error here mustn't look like a
     * failed redemption.
     */
    private function _clearCodeCaches(int $codeId): void
    {
        try {
            Craft::$app->getElements()->invalidateCachesForElement(new Code(['id' => $codeId]));
        } catch (Throwable $e) {
            GiftVoucher::error('Unable to clear the caches for gift voucher code {id}: {message}', [
                'id' => $codeId,
                'message' => $e->getMessage(),
            ]);
        }
    }

    private function _hasEnoughBalance(float $available, float $required): bool
    {
        return round($available - $required, 2) >= 0;
    }

    private function _hasBlockingPaymentClaim(array $reservations): bool
    {
        foreach ($reservations as $reservation) {
            // An empty hash means another request claimed the hold before Commerce persisted its transaction. A hold in
            // review doesn't block its own order, as some gateways throw an error for a declined card, which looks the same
            // as an unknown result. Its value still can't be used on another order.
            if (!$reservation->transactionHash) {
                return true;
            }
        }

        return false;
    }

    private function _amountsMatch(float $first, float $second): bool
    {
        return abs(round($first - $second, 2)) < 0.01;
    }

    private function _activeStatuses(): array
    {
        return [self::STATUS_HELD, self::STATUS_REVIEW];
    }

    private function _isActive(Reservation $reservation): bool
    {
        return in_array($reservation->status, $this->_activeStatuses(), true);
    }

    private function _isDefinitiveFailure(RequestResponseInterface $response): bool
    {
        return !$response->isSuccessful() && !$response->isProcessing() && !$response->isRedirect();
    }

    private function _getOtherLivePayment(Order $order, int $excludedTransactionId): ?PaymentTransaction
    {
        $transactions = Commerce::getInstance()->getTransactions()->getAllTopLevelTransactionsByOrderId($order->id);

        foreach ($transactions as $transaction) {
            if ($transaction->id === $excludedTransactionId) {
                continue;
            }

            // Commerce leaves an off-site attempt as a redirect for good, and records a decline on a child transaction.
            if ($transaction->status === TransactionRecord::STATUS_REDIRECT && $this->_getLatestChildTransaction($transaction)?->status === TransactionRecord::STATUS_FAILED) {
                continue;
            }

            // A separate attempt may still settle, or may already have settled before order completion finished.
            if (in_array($transaction->status, [TransactionRecord::STATUS_PENDING, TransactionRecord::STATUS_REDIRECT, TransactionRecord::STATUS_PROCESSING, TransactionRecord::STATUS_SUCCESS], true)) {
                return $transaction;
            }
        }

        return null;
    }

    private function _getDeclinedOffSitePayment(PaymentTransaction $transaction): ?PaymentTransaction
    {
        $payment = $transaction->getParent();

        // A failed capture or refund also has a parent, but says nothing about whether the payment itself went through.
        if ($payment?->status !== TransactionRecord::STATUS_REDIRECT || $transaction->type !== $payment->type) {
            return null;
        }

        // Don't trust a decline for a payment that already succeeded.
        return Commerce::getInstance()->getTransactions()->isTransactionSuccessful($payment) ? null : $payment;
    }

    private function _getLatestChildTransaction(PaymentTransaction $transaction): ?PaymentTransaction
    {
        $children = Commerce::getInstance()->getTransactions()->getChildrenByTransactionId($transaction->id);
        usort($children, static fn(PaymentTransaction $first, PaymentTransaction $second): int => $first->id <=> $second->id);

        return $children ? end($children) : null;
    }
}
