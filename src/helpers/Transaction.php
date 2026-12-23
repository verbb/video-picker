<?php
namespace verbb\videopicker\helpers;

use Craft;

use yii\db\Exception as DbException;

use Throwable;

/**
 * Craft saves elements in a transaction. A deadlock undoes all of it on MySQL, and any failed query does on PostgreSQL.
 * Code that handles errors during a save has to pass that on, or Craft carries on and reports a save that was undone.
 */
class Transaction
{
    // Static Methods
    // =========================================================================

    public static function isOpen(): bool
    {
        $db = Craft::$app->getDb();

        // Ask PDO too, as Yii still counts a transaction that a schema change in a migration has committed.
        return $db->getTransaction() !== null && $db->pdo->inTransaction();
    }

    /**
     * Throws if a transaction that was open is gone. `$wasOpen` is `isOpen()` from before the work, and `$e` is the error
     * that was caught, if there was one.
     */
    public static function assertStillOpen(bool $wasOpen, ?Throwable $e = null): void
    {
        if (!$wasOpen) {
            return;
        }

        try {
            // PDO only learns that MySQL ended the transaction from the next query. PostgreSQL refuses the query instead.
            Craft::$app->getDb()->createCommand('SELECT 1')->noCache()->queryScalar();
        } catch (Throwable $queryError) {
            throw $e ?? $queryError;
        }

        if (!self::isOpen()) {
            throw $e ?? new DbException('The database transaction ended while a video was being looked up, so some changes may not be saved. Save again.');
        }
    }
}
