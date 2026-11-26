<?php

namespace Datacrest\Automation\Foundation\Support;

use CodeIgniter\Database\BaseConnection;

/**
 * Transactions that fail loudly. CodeIgniter 4 does NOT throw on a failed query inside a transaction by default
 * (it returns false and only marks the transaction failed), so a manual transBegin()/transCommit() would commit
 * whatever did succeed. Every automation transaction goes through here: exceptions are switched on while it runs
 * (a failed query then rolls back everything and throws) and switched off again afterwards, so the site's own
 * code on the same connection keeps CodeIgniter's default behaviour.
 */
final class Tx
{
    public static function begin(BaseConnection $db): void
    {
        if ($db->transDepth === 0) {
            $db->resetTransStatus(); // CodeIgniter keeps a failed status from any earlier transaction on this connection
        }
        $db->transException(true)->transBegin();
    }

    public static function commit(BaseConnection $db): void
    {
        $failed = $db->transStatus() === false;
        if ($failed) {
            $db->transRollback();
        } else {
            $db->transCommit();
        }
        self::done($db);
        if ($failed) {
            throw new \RuntimeException('A database step failed; nothing was saved.');
        }
    }

    public static function rollback(BaseConnection $db): void
    {
        $db->transRollback();
        self::done($db);
    }

    private static function done(BaseConnection $db): void
    {
        if ($db->transDepth === 0) {
            $db->transException(false)->resetTransStatus();
        }
    }
}
