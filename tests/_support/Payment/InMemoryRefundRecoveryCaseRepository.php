<?php

declare(strict_types=1);

namespace Tests\Support\Payment;

use CodeIgniter\Database\Exceptions\DatabaseException;
use Modules\Payment\Domain\Contracts\RefundRecoveryCaseRepositoryInterface;
use Modules\Payment\Domain\Entities\RefundRecoveryCase;

/**
 * In-memory refund recovery-case repository (P1-RF-02 follow-up — retry
 * & recovery test lanes): array storage satisfying the domain repository
 * contract, including the UNIQUE refund_id semantics (a second insert
 * for one operation throws the duplicate-key posture the database lane
 * enforces physically).
 *
 * P1-FIN-RR-02 (durable recovery case): the duplicate posture is now the
 * EXACT driver signature the SQLite lane raises physically
 * ("UNIQUE constraint failed: refund_recovery_cases.refund_id") so the
 * production classifier (Common\Persistence\UniqueKeyViolation) decides
 * identically in-memory and in-database. Failure-injection knob
 * ($failNextInsertWith) lets the persistence tests script insert/commit
 * failures (FK violations, transaction failures) WITHOUT classifying
 * them as duplicates.
 */
final class InMemoryRefundRecoveryCaseRepository implements RefundRecoveryCaseRepositoryInterface
{
    /** @var array<int, RefundRecoveryCase> case id => row */
    public array $rows = [];

    /** Scripted next-insert failure (insert/commit/FK shapes — never a duplicate). */
    public ?\Throwable $failNextInsertWith = null;

    private int $nextId = 1;

    public function insert(RefundRecoveryCase $case): int
    {
        if ($this->failNextInsertWith !== null) {
            $failure       = $this->failNextInsertWith;
            $this->failNextInsertWith = null;

            throw $failure;
        }

        foreach ($this->rows as $existing) {
            if ($existing->refundId === $case->refundId) {
                // The UNIQUE (refund_id) anchor's duplicate-key posture —
                // the SQLite driver's exact exception shape.
                throw new DatabaseException(
                    'UNIQUE constraint failed: refund_recovery_cases.refund_id',
                    19,
                );
            }
        }

        $id = $this->nextId++;

        $this->rows[$id] = RefundRecoveryCase::fromRow(
            $case->toInsertRow() + [
                'id'         => $id,
                'created_at' => '2026-12-24 12:00:00',
                'updated_at' => '2026-12-24 12:00:00',
            ],
        );

        return $id;
    }

    public function findForRefund(int $refundId): ?RefundRecoveryCase
    {
        foreach ($this->rows as $case) {
            if ($case->refundId === $refundId) {
                return $case;
            }
        }

        return null;
    }

    public function find(int $caseId): ?RefundRecoveryCase
    {
        return $this->rows[$caseId] ?? null;
    }

    /**
     * P1-FIN-RR-03: unit-lane stand-in for the identity-locking read
     * (the in-memory lane has no row locks — the MySQL concurrency lane
     * carries the FOR UPDATE proof).
     */
    public function lockForUpdate(int $caseId): ?RefundRecoveryCase
    {
        return $this->find($caseId);
    }

    /** @return list<RefundRecoveryCase> */
    public function listOpen(int $limit): array
    {
        $open = array_values(array_filter(
            $this->rows,
            static fn (RefundRecoveryCase $case): bool => $case->isOpen(),
        ));

        usort($open, static fn (RefundRecoveryCase $a, RefundRecoveryCase $b): int => ($a->id ?? 0) <=> ($b->id ?? 0));

        return array_slice($open, 0, $limit);
    }

    public function resolve(
        int $caseId,
        string $resolution,
        int $resolvedBy,
        string $evidenceRef,
        string $resolvedAt,
    ): void {
        $case = $this->rows[$caseId] ?? null;

        if ($case === null) {
            return;
        }

        $this->rows[$caseId] = RefundRecoveryCase::fromRow(array_merge($case->toArray(), [
            'status'       => RefundRecoveryCase::STATUS_RESOLVED,
            'resolution'   => $resolution,
            'resolved_by'  => $resolvedBy,
            'evidence_ref' => $evidenceRef,
            'resolved_at'  => $resolvedAt,
        ]));
    }

    /**
     * P1-FIN-RR-03: the unit-lane mirror of the conditional
     * compare-and-set resolution — only an OPEN row resolves; a
     * same-resolution replay answers 'idempotent', a different one
     * 'conflict'; committed stamps are never overwritten.
     */
    public function resolveIfOpen(
        int $caseId,
        string $resolution,
        ?int $resolvedBy,
        ?string $evidenceRef,
        string $resolvedAt,
    ): string {
        $case = $this->rows[$caseId] ?? null;

        if ($case === null) {
            return 'missing';
        }

        if (! $case->isOpen()) {
            return $case->resolution === $resolution ? 'idempotent' : 'conflict';
        }

        $this->rows[$caseId] = RefundRecoveryCase::fromRow(array_merge($case->toArray(), [
            'status'       => RefundRecoveryCase::STATUS_RESOLVED,
            'resolution'   => $resolution,
            'resolved_by'  => $resolvedBy,
            'evidence_ref' => $evidenceRef,
            'resolved_at'  => $resolvedAt,
        ]));

        return 'resolved';
    }
}
