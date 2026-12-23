<?php

declare(strict_types=1);

namespace Modules\Finance\Infrastructure\Repositories;

use Common\Time\Clock;
use Modules\Finance\Domain\Contracts\RefundAllocationRepositoryInterface;
use Modules\Finance\Domain\Entities\RefundAllocation;
use Modules\Finance\Infrastructure\Models\RefundAllocationCreatorModel;
use Modules\Finance\Infrastructure\Models\RefundAllocationModel;

/**
 * finance_refund_allocations database repository (P1-RF-01, ADR-0031).
 *
 * lockForOrder() is the SERIALIZATION ANCHOR of the refund-adjustment
 * boundary: the identity locking read (UNIQUE order_id equality + FOR
 * UPDATE on MySQLi) loads the allocation row AND its per-creator rows
 * together — the per-creator rows MUST be part of the locking read so a
 * concurrent loser re-reads the WINNER's committed cumulative state, not
 * the pre-lock InnoDB REPEATABLE READ snapshot (the F-06 snapshot-poisoning
 * discipline; see the interface docblock). Non-MySQLi drivers (the SQLite
 * test lane) take the plain in-transaction re-read — one connection
 * serializes writers.
 *
 * saveApplied() rewrites the per-creator applied rows (delete + batch
 * insert) INSIDE the caller's open transaction — a projection rewrite,
 * not a ledger mutation: ledger rows stay append-only (invariant 9); the
 * per-creator state is always the full current allocation.
 *
 * @covers FIN-002 P1-RF-01
 */
final class DatabaseRefundAllocationRepository implements RefundAllocationRepositoryInterface
{
    private const COLUMNS = 'id, order_id, currency, captured_total_minor, discount_minor, '
        . 'cumulative_buyer_refund_minor, cumulative_subsidy_reversal_minor, '
        . 'cumulative_creator_reversal_minor, allocation_version, created_at, updated_at';

    public function __construct(
        private readonly RefundAllocationModel $model,
        private readonly RefundAllocationCreatorModel $creatorModel,
        private readonly Clock $clock,
    ) {
    }

    public function lockForOrder(int $orderId): ?RefundAllocation
    {
        $db = $this->model->db();

        $compiled = $this->model->builder()
            ->select(self::COLUMNS)
            ->where('order_id', $orderId)
            ->limit(1)
            ->getCompiledSelect();

        $suffix = $db->DBDriver === 'MySQLi' ? ' FOR UPDATE' : '';
        $row    = $db->query($compiled . $suffix)->getRowArray();

        if ($row === null) {
            return null;
        }

        // The per-creator applied rows belong to the LOCKING read (the
        // F-06 snapshot rule): MySQLi takes them FOR UPDATE with the
        // allocation row; every other driver re-reads them plainly.
        $creators = $this->creatorRows((int) $row['id']);

        return RefundAllocation::fromRow($row, $creators);
    }

    public function insert(RefundAllocation $allocation): int
    {
        $now = $this->clock->nowString();

        try {
            $this->model->builder()->insert([
                'order_id'                           => $allocation->orderId,
                'currency'                           => $allocation->currency,
                'captured_total_minor'               => $allocation->capturedTotalMinor,
                'discount_minor'                     => $allocation->discountMinor,
                'cumulative_buyer_refund_minor'      => $allocation->cumulativeBuyerRefundMinor,
                'cumulative_subsidy_reversal_minor'  => $allocation->cumulativeSubsidyReversalMinor,
                'cumulative_creator_reversal_minor' => $allocation->cumulativeCreatorReversalMinor,
                'allocation_version'                => $allocation->allocationVersion,
                'created_at'                        => $allocation->createdAt?->format('Y-m-d H:i:s') ?? $now,
                'updated_at'                        => $allocation->updatedAt?->format('Y-m-d H:i:s') ?? $now,
            ]);
        } catch (\Throwable $e) {
            // The UNIQUE (order_id) identity rejects the cold-create race:
            // surface it as the domain collision instead of a raw driver
            // error (same posture as the ledger source_key anchor).
            throw new \RuntimeException(
                'Refund allocation anchor insert rejected (duplicate anchor for order #'
                . $allocation->orderId . '): ' . $e->getMessage(),
                0,
                $e,
            );
        }

        return (int) $this->model->db()->insertID();
    }

    public function saveApplied(RefundAllocation $allocation): void
    {
        $now = $this->clock->nowString();

        $this->model->builder()->where('id', $allocation->id)->update([
            'cumulative_buyer_refund_minor'      => $allocation->cumulativeBuyerRefundMinor,
            'cumulative_subsidy_reversal_minor'  => $allocation->cumulativeSubsidyReversalMinor,
            'cumulative_creator_reversal_minor' => $allocation->cumulativeCreatorReversalMinor,
            'allocation_version'                => $allocation->allocationVersion,
            'updated_at'                        => $now,
        ]);

        // The per-creator applied projection is rewritten atomically with
        // the order-level cumulative columns (the caller's transaction):
        // delete + batch insert — no dialect-specific upserts.
        $this->creatorModel->builder()->where('allocation_id', $allocation->id)->delete();

        $rows = [];

        foreach ($allocation->perCreatorApplied as $creatorId => $appliedMinor) {
            $rows[] = [
                'allocation_id'          => $allocation->id,
                'creator_id'             => $creatorId,
                'applied_reversal_minor' => $appliedMinor,
                'created_at'             => $now,
                'updated_at'             => $now,
            ];
        }

        if ($rows !== []) {
            $this->creatorModel->builder()->insertBatch($rows);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function creatorRows(int $allocationId): array
    {
        $db = $this->creatorModel->db();

        $compiled = $this->creatorModel->builder()
            ->select('allocation_id, creator_id, applied_reversal_minor')
            ->where('allocation_id', $allocationId)
            ->getCompiledSelect();

        $suffix = $db->DBDriver === 'MySQLi' ? ' FOR UPDATE' : '';

        return $db->query($compiled . $suffix)->getResultArray();
    }
}
