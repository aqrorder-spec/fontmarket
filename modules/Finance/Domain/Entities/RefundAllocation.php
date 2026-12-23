<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Entities;

use DateTimeImmutable;

/**
 * P1-RF-01 cumulative refund allocation state for ONE order — the
 * Finance-side projection of "how much of the buyer's cumulative refund
 * has the ledger applied so far", and the SERIALIZATION ANCHOR every
 * refund-adjustment event locks before computing deltas
 * (docs/plans/2026-12-24-financial-p1-refund-allocation.md).
 *
 * NOT a ledger fact (ledger rows stay append-only): this is authoritative
 * derived state — cumulative_buyer_refund_minor advances by each applied
 * event's amount; cumulative subsidy/creator-reversal/per-creator applied
 * values are what the ledger has ACTUALLY booked, so the delta booked for
 * each new event is new cumulative allocation minus the STORED applied
 * allocation (never a recomputation of history).
 *
 * captured_total_minor / discount_minor are SNAPSHOTTED at anchor creation
 * (the order snapshot is immutable); a later disagreement is treated as
 * drift and HELD, never re-baselined.
 *
 * @covers FIN-002 P1-RF-01
 */
final class RefundAllocation
{
    /**
     * @param array<int, int> $perCreatorApplied creatorId => applied reversal minor
     */
    public function __construct(
        public readonly int $id,
        public readonly int $orderId,
        public readonly string $currency,
        public readonly int $capturedTotalMinor,
        public readonly int $discountMinor,
        public readonly int $cumulativeBuyerRefundMinor,
        public readonly int $cumulativeSubsidyReversalMinor,
        public readonly int $cumulativeCreatorReversalMinor,
        public readonly int $allocationVersion,
        public readonly array $perCreatorApplied,
        public readonly ?DateTimeImmutable $createdAt,
        public readonly ?DateTimeImmutable $updatedAt,
    ) {
    }

    /** Not-yet-persisted cold anchor (id 0, zeros, version 0); repositories assign the id. */
    public static function new(
        int $orderId,
        string $currency,
        int $capturedTotalMinor,
        int $discountMinor,
        ?DateTimeImmutable $createdAt = null,
    ): self {
        return new self(
            0,
            $orderId,
            $currency,
            $capturedTotalMinor,
            $discountMinor,
            0,
            0,
            0,
            0,
            [],
            $createdAt,
            $createdAt,
        );
    }

    /**
     * The applied state after ONE booked refund operation: new cumulative
     * totals + per-creator applied allocation; the allocation version
     * advances by one (an auditable monotonic counter of applied events).
     *
     * @param array<int, int> $perCreatorApplied
     */
    public function withApplied(int $cumulativeBuyerRefund, int $cumulativeSubsidyReversal, array $perCreatorApplied): self
    {
        return new self(
            $this->id,
            $this->orderId,
            $this->currency,
            $this->capturedTotalMinor,
            $this->discountMinor,
            $cumulativeBuyerRefund,
            $cumulativeSubsidyReversal,
            array_sum($perCreatorApplied),
            $this->allocationVersion + 1,
            $perCreatorApplied,
            $this->createdAt,
            $this->updatedAt,
        );
    }

    /**
     * @param array<int, array<string, mixed>> $creatorRows rows with creator_id / applied_reversal_minor
     * @param array<string, mixed>             $row        allocation row
     */
    public static function fromRow(array $row, array $creatorRows): self
    {
        $applied = [];

        foreach ($creatorRows as $creatorRow) {
            $applied[(int) ($creatorRow['creator_id'] ?? 0)] = (int) ($creatorRow['applied_reversal_minor'] ?? 0);
        }

        ksort($applied, SORT_NUMERIC);

        return new self(
            (int) ($row['id'] ?? 0),
            (int) ($row['order_id'] ?? 0),
            (string) ($row['currency'] ?? ''),
            (int) ($row['captured_total_minor'] ?? 0),
            (int) ($row['discount_minor'] ?? 0),
            (int) ($row['cumulative_buyer_refund_minor'] ?? 0),
            (int) ($row['cumulative_subsidy_reversal_minor'] ?? 0),
            (int) ($row['cumulative_creator_reversal_minor'] ?? 0),
            (int) ($row['allocation_version'] ?? 0),
            $applied,
            isset($row['created_at']) && $row['created_at'] !== null
                ? new DateTimeImmutable((string) $row['created_at']) : null,
            isset($row['updated_at']) && $row['updated_at'] !== null
                ? new DateTimeImmutable((string) $row['updated_at']) : null,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id'                                 => $this->id,
            'order_id'                           => $this->orderId,
            'currency'                           => $this->currency,
            'captured_total_minor'               => $this->capturedTotalMinor,
            'discount_minor'                      => $this->discountMinor,
            'cumulative_buyer_refund_minor'       => $this->cumulativeBuyerRefundMinor,
            'cumulative_subsidy_reversal_minor'   => $this->cumulativeSubsidyReversalMinor,
            'cumulative_creator_reversal_minor'  => $this->cumulativeCreatorReversalMinor,
            'allocation_version'                 => $this->allocationVersion,
            'per_creator_applied'                => $this->perCreatorApplied,
        ];
    }
}
