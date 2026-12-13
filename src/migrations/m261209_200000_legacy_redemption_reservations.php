<?php
namespace verbb\giftvoucher\migrations;

use verbb\giftvoucher\services\Reservations;

use craft\db\Migration;
use craft\db\Query;

/**
 * Gives redemptions recorded before checkout holds existed (4.0.19 and earlier) the spent hold that 4.0.20 and later
 * use as proof an order's voucher value was already taken. Without it, paying the rest of one of those orders checks
 * the code's balance again as if the voucher was newly applied. That either refuses the payment or places a second
 * hold on the code, which Retry then debits a second time.
 */
class m261209_200000_legacy_redemption_reservations extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        if (!$this->db->tableExists('{{%giftvoucher_reservations}}') || !$this->db->columnExists('{{%giftvoucher_redemptions}}', 'reservationId')) {
            return true;
        }

        // Holds are unique per code and order number, so group the legacy ledger the same way.
        $legacyRedemptions = (new Query())
            ->select([
                'codeId' => 'redemptions.codeId',
                'orderId' => 'redemptions.orderId',
                'orderNumber' => 'orders.number',
                'amount' => 'SUM([[redemptions.amount]])',
                'redemptionId' => 'MIN([[redemptions.id]])',
                'dateRedeemed' => 'MIN([[redemptions.dateCreated]])',
            ])
            ->from(['redemptions' => '{{%giftvoucher_redemptions}}'])
            ->innerJoin(['orders' => '{{%commerce_orders}}'], '[[orders.id]] = [[redemptions.orderId]]')
            ->where(['redemptions.reservationId' => null])
            ->andWhere(['not', ['redemptions.codeId' => null]])
            ->andWhere(['not', ['orders.number' => null]])
            ->groupBy(['redemptions.codeId', 'redemptions.orderId', 'orders.number'])
            ->all($this->db);

        foreach ($legacyRedemptions as $legacyRedemption) {
            $amount = round((float)$legacyRedemption['amount'], 2);

            // Zero-value vouchers were never debited, and checkout ignores them too.
            if ($amount <= 0) {
                continue;
            }

            $reservation = (new Query())
                ->select(['id', 'amount', 'status'])
                ->from('{{%giftvoucher_reservations}}')
                ->where([
                    'codeId' => $legacyRedemption['codeId'],
                    'orderNumber' => $legacyRedemption['orderNumber'],
                ])
                ->one($this->db);

            if (!$reservation) {
                $this->insert('{{%giftvoucher_reservations}}', [
                    'codeId' => $legacyRedemption['codeId'],
                    'orderId' => $legacyRedemption['orderId'],
                    'orderNumber' => $legacyRedemption['orderNumber'],
                    'amount' => $amount,
                    'status' => Reservations::STATUS_SPENT,
                    'dateResolved' => $legacyRedemption['dateRedeemed'],
                ]);

                $reservationId = (int)$this->db->getLastInsertID('{{%giftvoucher_reservations}}');
            } else {
                // A payment taken since upgrading may already have placed a second hold for the value this order spent.
                // Resolve that hold as the redemption it duplicates. Anything else (a hold that was already redeemed
                // again, or one for a different amount) is left for review in the control panel.
                $isDuplicateHold = $reservation['status'] !== Reservations::STATUS_SPENT
                    && abs(round((float)$reservation['amount'] - $amount, 2)) < 0.01
                    && !(new Query())
                        ->from('{{%giftvoucher_redemptions}}')
                        ->where(['reservationId' => $reservation['id']])
                        ->exists($this->db);

                if (!$isDuplicateHold) {
                    continue;
                }

                $reservationId = (int)$reservation['id'];

                $this->update('{{%giftvoucher_reservations}}', [
                    'status' => Reservations::STATUS_SPENT,
                    'message' => null,
                    'dateResolved' => $legacyRedemption['dateRedeemed'],
                ], ['id' => $reservationId]);
            }

            // Each hold links to a single redemption, so link the first one recorded for this code and order.
            $this->update('{{%giftvoucher_redemptions}}', [
                'reservationId' => $reservationId,
            ], ['id' => $legacyRedemption['redemptionId']]);
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261209_200000_legacy_redemption_reservations cannot be reverted.\n";

        return false;
    }
}
