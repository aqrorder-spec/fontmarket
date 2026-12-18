<?php

declare(strict_types=1);

namespace Modules\Identity\Infrastructure;

use CodeIgniter\Database\BaseConnection;
use Config\Database;
use Throwable;

/**
 * Small helper exposing the transacting DB connection to application
 * handlers (PRD §9.3: Application orchestrates transactions; invariant 15:
 * outbox appends happen inside the SAME transaction as the state change).
 *
 * Uses the default connection group (MySQL 8.4 in runtime, SQLite in tests
 * — Config\Database switches by environment).
 */
final class DatabaseProvider
{
    /**
     * Shared default connection (also the connection transactions run on).
     */
    public function connection(): BaseConnection
    {
        $db = Database::connect();

        assert($db instanceof BaseConnection);

        return $db;
    }

    /**
     * Runs $action inside a single transaction on the default connection;
     * rolls back and rethrows on any failure.
     *
     * @template T
     *
     * @param callable(): T $action
     *
     * @return T
     *
     * @throws Throwable whatever $action threw (after rollback)
     */
    public function transact(callable $action): mixed
    {
        $db = $this->connection();

        $db->transBegin();

        try {
            $result = $action();

            if ($db->transStatus() === false) {
                // A statement inside the transaction already failed silently
                // (CI4 deferred error mode) — treat it as a rollback case.
                throw new \RuntimeException('Transaction failed: a statement reported an error.');
            }

            $db->transCommit();

            return $result;
        } catch (Throwable $failure) {
            $db->transRollback();

            throw $failure;
        }
    }
}
