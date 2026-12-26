<?php
namespace verbb\giftvoucher\helpers;

use verbb\giftvoucher\elements\Code;

use Craft;
use craft\db\Query;

use yii\db\Expression;

class CodeHelper
{
    // Static Methods
    // =========================================================================

    /**
     * Get a code either codeKey, elementId or if it is already a code, just return it
     *
     * @param $code
     *
     * @return Code|null
     * @author Robin Schambach
     * @since  18.12.2019
     */
    public static function getCode($code): ?Code
    {
        if (is_string($code) === true) {
            return self::getCodeByKey($code);
        }

        if (is_numeric($code)) {
            return Code::findOne($code);
        }

        if ($code instanceof Code) {
            return $code;
        }

        return null;
    }

    /**
     * Find the code for a key entered by a customer. MySQL compares code keys in any letter case, but PostgreSQL
     * compares them exactly. So on PostgreSQL, a key with no exact match falls back to any letter case, as long as
     * only one code matches.
     */
    public static function getCodeByKey(string $codeKey): ?Code
    {
        $code = Code::findOne(['codeKey' => $codeKey]);

        if ($code || !Craft::$app->getDb()->getIsPgsql()) {
            return $code;
        }

        // A disabled code with this exact key still comes first, so the key doesn't resolve to another code.
        if (Code::find()->codeKey($codeKey)->status(null)->exists()) {
            return null;
        }

        // Count codes of every status, so a key that also matches a disabled code isn't treated as matching one.
        $codeIds = Code::find()
            ->status(null)
            ->andWhere(self::anyCaseCondition($codeKey))
            ->limit(2)
            ->ids();

        if (count($codeIds) !== 1) {
            return null;
        }

        return Code::find()->id($codeIds[0])->one();
    }

    /**
     * Whether a code key is already used, including by a disabled or trashed code. On PostgreSQL, a key that differs from
     * an existing one only by letter case counts as used, so a customer's key can't match more than one code.
     */
    public static function isCodeKeyUsed(string $codeKey): bool
    {
        // Check the table, because its unique index covers every code, while a code query leaves some out.
        return (new Query())
            ->from(['giftvoucher_codes' => '{{%giftvoucher_codes}}'])
            ->where(Craft::$app->getDb()->getIsPgsql() ? self::anyCaseCondition($codeKey) : ['giftvoucher_codes.codeKey' => $codeKey])
            ->exists();
    }

    private static function anyCaseCondition(string $codeKey): Expression
    {
        return new Expression('LOWER([[giftvoucher_codes.codeKey]]) = LOWER(:codeKey)', [':codeKey' => $codeKey]);
    }
}
