<?php

declare(strict_types=1);

namespace Modules\Payment\Infrastructure\Repositories;

use Modules\Payment\Domain\Contracts\RefundRecoveryCaseRepositoryInterface;
use Modules\Payment\Domain\Entities\RefundRecoveryCase;
use Modules\Payment\Infrastructure\Models\RefundRecoveryCaseModel;

/**
 * CI4 implementation of the refund recovery-case repository (P1-RF-02
 * follow-up — retry & recovery).
 *
 * Explicit projections everywhere; the one post-insert mutation is
 * resolve() (a one-way open → resolved stamp capturing the operator,
 * the disposition, and the evidence reference). Cases are never
 * deleted; the UNIQUE refund_id anchor makes the insert idempotent per
 * operation under a true race (the caller's boundary rolls the loser).
 *
 * @covers PAY-007 P1-RF-02
 */
final class DatabaseRefundRecoveryCaseRepository implements RefundRecoveryCaseRepositoryInterface
{
    private const PROJECTION = 'id, refund_id, refund_ref, payment_transaction_id, order_id, provider, '
        . 'provider_capture_id, amount_minor, currency, reason_code, status, resolution, evidence_ref, '
        . 'resolved_by, created_at, updated_at, resolved_at';

    public function __construct(
        private readonly RefundRecoveryCaseModel $model,
    ) {
    }

    public function insert(RefundRecoveryCase $case): int
    {
        $this->model->insert($case->toInsertRow());

        return (int) $this->model->getInsertID();
    }

    public function findForRefund(int $refundId): ?RefundRecoveryCase
    {
        return $this->hydrate(
            $this->builder()->select(self::PROJECTION)->where('refund_id', $refundId)->limit(1)->get()->getRowArray(),
        );
    }

    public function find(int $caseId): ?RefundRecoveryCase
    {
        return $this->hydrate(
            $this->builder()->select(self::PROJECTION)->where('id', $caseId)->limit(1)->get()->getRowArray(),
        );
    }

    /**
     * P1-FIN-RR-03 §C: the identity-locking read — SELECT ... FOR UPDATE
     * on MySQLi (the manual-resolution boundary re-reads canonical case
     * state under this lock); the plain read on SQLite (the MySQL
     * concurrency lane carries the lock proof).
     */
    public function lockForUpdate(int $caseId): ?RefundRecoveryCase
    {
        $db = $this->model->db();

        if ($db->DBDriver !== 'MySQLi') {
            return $this->find($caseId);
        }

        $compiled = $this->builder()
            ->select(self::PROJECTION)
            ->where('id', $caseId)
            ->limit(1)
            ->getCompiledSelect();

        $row = $db->query($compiled . ' FOR UPDATE')->getRowArray();

        return $row === null ? null : RefundRecoveryCase::fromRow($row);
    }

    /** @return list<RefundRecoveryCase> */
    public function listOpen(int $limit): array
    {
        $rows = $this->builder()
            ->select(self::PROJECTION)
            ->where('status', RefundRecoveryCase::STATUS_OPEN)
            ->orderBy('id', 'ASC')
            ->limit($limit)
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): RefundRecoveryCase => RefundRecoveryCase::fromRow($row),
            $rows,
        );
    }

    public function resolve(
        int $caseId,
        string $resolution,
        int $resolvedBy,
        string $evidenceRef,
        string $resolvedAt,
    ): void {
        $this->model->update($caseId, [
            'status'      => RefundRecoveryCase::STATUS_RESOLVED,
            'resolution'  => $resolution,
            'resolved_by' => $resolvedBy,
            'evidence_ref' => $evidenceRef,
            'resolved_at'  => $resolvedAt,
        ]);
    }

    /**
     * P1-FIN-RR-03 §B: the CONDITIONAL compare-and-set resolution — the
     * UPDATE carries `AND status = 'open'` so only the FIRST committed
     * decision can win; zero affected rows re-reads the row and answers
     * idempotent (same resolution) / conflict (different resolution) /
     * missing. A committed decision's stamps are never overwritten.
     */
    public function resolveIfOpen(
        int $caseId,
        string $resolution,
        ?int $resolvedBy,
        ?string $evidenceRef,
        string $resolvedAt,
    ): string {
        $this->builder()
            ->where('id', $caseId)
            ->where('status', RefundRecoveryCase::STATUS_OPEN)
            ->update([
                'status'      => RefundRecoveryCase::STATUS_RESOLVED,
                'resolution'  => $resolution,
                'resolved_by' => $resolvedBy,
                'evidence_ref' => $evidenceRef,
                'resolved_at'  => $resolvedAt,
            ]);

        if ($this->model->db()->affectedRows() === 1) {
            return 'resolved';
        }

        $case = $this->find($caseId);

        if ($case === null) {
            return 'missing';
        }

        return $case->resolution === $resolution ? 'idempotent' : 'conflict';
    }

    // ------------------------------------------------------------------
    // Shared query helpers
    // ------------------------------------------------------------------

    private function builder(): \CodeIgniter\Database\BaseBuilder
    {
        return $this->model->builder();
    }

    /** @param array<string, mixed>|null $row */
    private function hydrate(?array $row): ?RefundRecoveryCase
    {
        return $row === null ? null : RefundRecoveryCase::fromRow($row);
    }
}
