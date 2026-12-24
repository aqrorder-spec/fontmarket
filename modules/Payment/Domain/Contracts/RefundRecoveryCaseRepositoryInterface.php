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
 * @covers PAY-007 P1-RF-02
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
     * The OPEN cases (oldest first, bounded) — the operator worklist /
     * reconcile-refunds visibility surface.
     *
     * @return list<RefundRecoveryCase>
     */
    public function listOpen(int $limit): array;

    /**
     * One-way resolution: stamp status resolved + the disposition +
     * operator + evidence + resolved_at. Guarded upstream (the resolve
     * command verifies the row is open inside its boundary).
     */
    public function resolve(
        int $caseId,
        string $resolution,
        int $resolvedBy,
        string $evidenceRef,
        string $resolvedAt,
    ): void;
}
