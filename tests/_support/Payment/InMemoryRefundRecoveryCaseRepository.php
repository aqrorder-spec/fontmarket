<?php

declare(strict_types=1);

namespace Tests\Support\Payment;

use Modules\Payment\Domain\Contracts\RefundRecoveryCaseRepositoryInterface;
use Modules\Payment\Domain\Entities\RefundRecoveryCase;

/**
 * In-memory refund recovery-case repository (P1-RF-02 follow-up — retry
 * & recovery test lanes): array storage satisfying the domain repository
 * contract, including the UNIQUE refund_id semantics (a second insert
 * for one operation throws the duplicate-key posture the database lane
 * enforces physically).
 */
final class InMemoryRefundRecoveryCaseRepository implements RefundRecoveryCaseRepositoryInterface
{
    /** @var array<int, RefundRecoveryCase> case id => row */
    public array $rows = [];

    private int $nextId = 1;

    public function insert(RefundRecoveryCase $case): int
    {
        foreach ($this->rows as $existing) {
            if ($existing->refundId === $case->refundId) {
                // The UNIQUE (refund_id) anchor's duplicate-key posture.
                throw new \RuntimeException('duplicate refund_id for a refund recovery case');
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
}
