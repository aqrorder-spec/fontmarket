<?php

declare(strict_types=1);

namespace Common\Tx;

use Closure;
use CodeIgniter\Database\BaseConnection;
use Throwable;

/**
 * THE three-valued-commit transaction helper (audit TXN-001, wave 3;
 * ADR-0029): one method that opens a transaction, runs the caller's
 * effects closure inside it, and commits with the SAME outcome
 * discipline `SettlePaymentSucceeded` established in session-19 —
 * generalized so every money-critical command shares it instead of each
 * re-implementing (or omitting) the checks.
 *
 * Outcome vocabulary (three-valued at the commit, typed at every arm):
 *   transBegin() === false     -> TransactionFailure::notOpened — zero
 *                                 writes happened;
 *   effects closure throws     -> rollback, the ORIGINAL exception is
 *                                 re-thrown (domain exception types
 *                                 surface unchanged for callers/tests);
 *   transStatus() === false    -> rollback + TransactionFailure::
 *                                 silentFailure — CI4 flags failed
 *                                 statements without throwing; a flagged
 *                                 transaction must never be committed
 *                                 (the pre-wave-3 commands committed
 *                                 these silently);
 *   transCommit() === false    -> the server already rolled back
 *                                 (deadlock 1213 path); rollback to
 *                                 close + TransactionFailure::
 *                                 commitRefused — definitively NOT
 *                                 committed;
 *   transCommit() throws       -> TransactionFailure::commitAmbiguous —
 *                                 the outcome may have landed; never
 *                                 claims success, never claims rollback;
 *   transCommit() === true     -> the closure's return value.
 *
 * The closure must perform its writes through the SHARED connection the
 * repositories already use (db_connect() is a CI4 singleton), so every
 * statement inside joins this boundary. Locking reads (`FOR UPDATE` via
 * the repositories' lockForUpdate seams) MUST be taken INSIDE the
 * closure — a lock outside an open transaction is a no-op on MySQL.
 *
 * Nested transactions: CI4 tolerates an inner transBegin (depth counter,
 * outermost wins) — but this helper is designed as the ONLY boundary of
 * a command; a closure that re-opens its own transaction forfeits the
 * three-valued guarantee and is a design error.
 *
 * @covers TXN-001
 */
final class AtomicTransaction
{
    /**
     * Run $effects inside one transaction with three-valued commit
     * semantics.
     *
     * @template T
     *
     * @param string              $context    diagnostic identity, e.g. 'orders#42'
     * @param Closure(): T        $effects    writes (and locking reads) inside the boundary
     * @param BaseConnection|null $connection shared CI4 connection (null = db_connect())
     *
     * @return T the closure's return value after a confirmed commit
     *
     * @throws TransactionFailure typed notOpened/silentFailure/commitRefused/commitAmbiguous
     */
    public static function run(string $context, Closure $effects, ?BaseConnection $connection = null): mixed
    {
        $db = $connection ?? db_connect();

        // Only the boundary that OPENS the physical transaction may reset
        // the strict-mode poison (P1-RF-01 CI-feedback). CI4's
        // handleTransStatus() flips transStatus on ANY failed statement
        // and NOTHING else resets it — in production the poisoned process
        // dies at the request boundary, but a same-process bounded retry
        // (an outbox-redelivery loop) would inherit the stale false flag
        // and fail spuriously forever, so a REAL fresh BEGIN must start
        // from a clean status. A NESTED no-op BEGIN (the depth-counter
        // arm: raw-transBegin commands like SettlePaymentSucceeded calling
        // MutateOrderStatus->AtomicTransaction inside) must NOT reset —
        // it would wipe the OUTER transaction's already-flagged silent
        // failure mid-flight and let a poisoned boundary commit (the S3
        // masking regression, run 51453330849).
        $depthBefore = $db->transDepth;

        if ($db->transBegin() === false) {
            // The boundary could not be opened: zero writes happened;
            // a typed failure, never a silent fallback to autocommit.
            throw TransactionFailure::notOpened($context);
        }

        if ($depthBefore === 0) {
            $db->resetTransStatus();
        }

        // Phase marker: 'effects' until a commit is attempted; decides
        // the catch arm (rollback + original exception vs ambiguous
        // commit with NO rollback claim).
        $phase = 'effects';

        try {
            $result = $effects();

            // Silent-failure mode: CI4 records failed statements on
            // transStatus() without throwing (unless transException is
            // on) — a flagged transaction must never be committed.
            if ($db->transStatus() === false) {
                $db->transRollback();

                throw TransactionFailure::silentFailure($context);
            }

            $phase = 'commit';

            if ($db->transCommit() === false) {
                // Commit refused (deadlock 1213 path: the server already
                // rolled back). The transaction is definitively NOT
                // committed — close it and surface the typed failure.
                $db->transRollback();

                throw TransactionFailure::commitRefused($context);
            }

            return $result;
        } catch (TransactionFailure $typed) {
            // Already typed and already closed (silentFailure rolled
            // itself back; commitRefused closed the refused boundary) —
            // surface as-is.
            throw $typed;
        } catch (Throwable $failure) {
            if ($phase === 'effects') {
                // Failure during the writes (or a thrown BEGIN-side
                // artifact): the transaction is open and uncommitted —
                // roll back and re-throw the ORIGINAL exception. Domain
                // exception types are part of the caller contract; the
                // helper never masks them.
                $db->transRollback();

                throw $failure;
            }

            // $phase === 'commit': transCommit() itself threw — the
            // outcome may have landed. NEVER claim a rollback and NEVER
            // claim success; surface the ambiguity typed.
            throw TransactionFailure::commitAmbiguous($context, $failure);
        }
    }
}
