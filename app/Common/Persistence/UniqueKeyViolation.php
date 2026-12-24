<?php

declare(strict_types=1);

namespace Common\Persistence;

use CodeIgniter\Database\Exceptions\DatabaseException;
use Throwable;

/**
 * Driver-specific UNIQUE-key violation classifier (P1-FIN-RR-02, financial
 * P1 remediation — durable recovery case): answers whether one thrown
 * database failure is a genuine duplicate-entry conflict on ONE named
 * table's unique anchor — the ONLY posture a caller may treat as the
 * idempotent "the row already exists" arm. Everything else (foreign-key
 * violation, connection failure, begin/commit failure, lock timeout,
 * deadlock) stays a FAILURE and must propagate.
 *
 * Deliberately narrow:
 *   - MySQL/MySQLi errno 1062 ("Duplicate entry ... for key ...") is a
 *     unique-index violation. FK violations carry errno 1451/1452 —
 *     a DIFFERENT number that shares SQLSTATE 23000, which is exactly why
 *     the generic SQLSTATE class must NEVER be used as duplicate proof.
 *   - SQLite3 signals "UNIQUE constraint failed: <table>.<column>" in
 *     the message (its FK failure reads "FOREIGN KEY constraint failed"
 *     and never matches).
 *   - A DatabaseException whose code/message fits neither shape is NOT a
 *     duplicate; a non-DatabaseException is NOT a duplicate.
 *
 * Callers must still VERIFY the existing row afterwards (a unique hit is
 * only the *signal* that a row exists — never proof the row is valid for
 * the current operation).
 */
final class UniqueKeyViolation
{
    /**
     * Is $failure a duplicate-entry violation of $table's unique key?
     */
    public static function onTable(Throwable $failure, string $table): bool
    {
        if (! $failure instanceof DatabaseException) {
            return false;
        }

        // MySQL 8 (MySQLi driver): errno 1062 is the duplicate-entry unique
        // violation. The FK shapes are 1451/1452 — distinct numbers, never
        // classified here.
        if ((int) $failure->getCode() === 1062) {
            return true;
        }

        // SQLite3 (the unit/integration lane): the message carries the
        // "<table>.<column>" anchor — WITH the configured DBPrefix when
        // one is set (e.g. "UNIQUE constraint failed:
        // db_refund_recovery_cases.refund_id"), so the match anchors on
        // the "<table>." suffix token, prefix-agnostic. The FK shape reads
        // "FOREIGN KEY constraint failed" and never matches.
        if (str_contains($failure->getMessage(), 'UNIQUE constraint failed: ')) {
            return str_contains($failure->getMessage(), $table . '.');
        }

        return false;
    }
}
