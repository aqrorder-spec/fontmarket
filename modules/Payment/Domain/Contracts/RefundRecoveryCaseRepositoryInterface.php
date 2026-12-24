<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Contracts;

use Modules\Payment\Domain\Entities\RefundRecoveryCase;

/**
 * Refund recovery-case persistence (P1-RF-02 follow-up — retry &
 * recovery): the durable manual-reconciliation ledger for OPEN refund
 * reservations whose provider outcome could not be resolved
 * automatically.
 *
 * One case per operation (UNIQUE refund_id); rows are never deleted —
 * resolution is a one-way guarded mutation capturing actor + evidence.
 * The repository participates in the caller's AtomicTransaction
 * boundary (inserts and resolutions join the recovery lane's commit).
 *
 * P1-FIN-RR-03 (financial P1 remediation — case lifecycle): the
 * conditional resolve-if-open CAS and the identity-locking read make
 * the case lifecycle converge with the refund lifecycle — only the
 * FIRST committed decision wins, a late caller can never overwrite a
 * committed resolution, and the same decision replaying is an
 * idempotent no-op.
 *
 * @covers PAY-007 P1-RF-02 P1-FIN-RR-03
 */
interface RefundRecoveryCaseRepositoryInterface
{
    /** Persist a fresh open case; returns the id. */
    public function insert(RefundRecoveryCase $case): int;

    /** The case of one refund operation (UNIQUE refund_id), null when none. */
    public function findForRefund(int $refundId): ?RefundRecoveryCase;

    /** The case row by its own id. */
    public function find(int $caseId): ?RefundRecoveryCase;

    /**
     * P1-FIN-RR-03 §C: the identity-locking read of the case row
     * (SELECT ... FOR UPDATE on MySQLi; the advisory read on SQLite) —
     * the manual-resolution boundary re-reads the CANONICAL case state
     * under this lock inside its transaction, never trusting a
     * pre-transaction snapshot for the decision.
     */
    public function lockForUpdate(int $caseId): ?RefundRecoveryCase;

    /**
     * The OPEN cases (oldest first, bounded) — the operator worklist /
     * reconcile-refunds visibility surface.
     *
     * @return list<RefundRecoveryCase>
     */
    public function listOpen(int $limit): array;

    /**
     * P1-FIN-RR-03 §B / P2-RR-10 (financial re-audit follow-up): the
     * CONDITIONAL compare-and-set resolution — ONE atomic UPDATE
     * guarded by `status = 'open'`, so only the FIRST committed decision
     * can win, and it is the ONLY write path to a resolution (the
     * former unconditional resolve() was removed — no unguarded write
     * may reach an already-resolved row's stamps). Returns the outcome
     * vocabulary:
     *
     *   'resolved'   — this call resolved the open case (the winner);
     *   'idempotent' — already resolved with the SAME resolution (the
     *                  same-decision replay is a no-op — no audit, no
     *                  actor/evidence overwrite);
     *   'conflict'   — already resolved with a DIFFERENT resolution
     *                  (the late caller's decision is refused — the
     *                  committed decision stands);
     *   'missing'    — the case id does not exist.
     *
     * A committed decision's actor, evidence, resolution, and timestamp
     * are never overwritten. A zero-affected-row UPDATE against a row
     * that is still open is a database FAILURE (an exception), never a
     * resolution verdict.
     */
    public function resolveIfOpen(
        int $caseId,
        string $resolution,
        ?int $resolvedBy,
        ?string $evidenceRef,
        string $resolvedAt,
    ): string;
}
