<?php

declare(strict_types=1);

namespace Tests\Support\Finance;

use Modules\Finance\Domain\Contracts\RefundAllocationRepositoryInterface;
use Modules\Finance\Domain\Entities\RefundAllocation;

/**
 * In-memory cumulative refund allocation fake for the Finance unit lanes
 * (P1-RF-01). Mirrors the Database repository semantics: lockForOrder is
 * the identity read (no physical row lock exists in-memory — the
 * single-threaded unit lane is the whole serialization here), insert
 * enforces the UNIQUE order_id identity, saveApplied rewrites the
 * per-creator applied rows.
 */
final class InMemoryRefundAllocationRepository implements RefundAllocationRepositoryInterface
{
    /** @var array<int, RefundAllocation> orderId => allocation */
    public array $byOrder = [];

    private int $sequence = 1;

    public function lockForOrder(int $orderId): ?RefundAllocation
    {
        return $this->byOrder[$orderId] ?? null;
    }

    public function insert(RefundAllocation $allocation): int
    {
        if (isset($this->byOrder[$allocation->orderId])) {
            throw new \RuntimeException(
                'Refund allocation insert rejected (duplicate anchor for order #' . $allocation->orderId . ').',
            );
        }

        $stored = new RefundAllocation(
            $this->sequence++,
            $allocation->orderId,
            $allocation->currency,
            $allocation->capturedTotalMinor,
            $allocation->discountMinor,
            $allocation->cumulativeBuyerRefundMinor,
            $allocation->cumulativeSubsidyReversalMinor,
            $allocation->cumulativeCreatorReversalMinor,
            $allocation->allocationVersion,
            $allocation->perCreatorApplied,
            $allocation->createdAt,
            $allocation->updatedAt,
        );

        $this->byOrder[$stored->orderId] = $stored;

        return $stored->id;
    }

    public function saveApplied(RefundAllocation $allocation): void
    {
        $this->byOrder[$allocation->orderId] = $allocation;
    }
}
