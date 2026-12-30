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

        $depthBefore = $db->transDepth;

        $db->transBegin();

        // PM-RIDER-01 (PM-AUD-05 §2.4, the AtomicTransaction P1-RF-01
        // discipline): only the boundary that OPENS the physical
        // transaction may clear the strict-mode poison — CI4's
        // handleTransStatus() flips transStatus on ANY failed statement
        // and nothing else resets it, so a same-process bounded retry
        // (an outbox-redelivery loop) would inherit the stale false flag
        // and fail spuriously forever. A NESTED no-op BEGIN must NOT
        // reset — it would wipe the OUTER boundary's already-flagged
        // silent failure mid-flight (the S3 masking regression).
        if ($depthBefore === 0) {
            $db->resetTransStatus();
        }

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
