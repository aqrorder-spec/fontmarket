<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Entities;

use DateTimeImmutable;

/**
 * Creator statement: the generated, immutable-in-practice per
 * (creator, period, currency) roll-up (FIN-003). Regeneration of the same
 * period is idempotent — the repository/UNIQUE key rejects duplicates and
 * the command returns the existing row id.
 *
 * @covers FIN-003
 */
final class CreatorStatement
{
    public function __construct(
        public readonly int $id,
        public readonly int $creatorId,
        public readonly DateTimeImmutable $periodStart,
        public readonly DateTimeImmutable $periodEnd,
        public readonly string $currency,
        public readonly int $grossMinor,
        public readonly int $feeMinor,
        public readonly int $refundMinor,
        public readonly int $adjustmentMinor,
        public readonly int $payableMinor,
        public readonly ?DateTimeImmutable $generatedAt,
    ) {
    }

    /**
     * New, not-yet-persisted statement (id 0). Payable is computed at
     * generation: gross - fee - refund - adjustment (clamped at 0 for the
     * unsigned column; payouts are NOT deducted — they are listed in the
     * creator's payout history instead).
     */
    public static function new(
        int $creatorId,
        DateTimeImmutable $periodStart,
        DateTimeImmutable $periodEnd,
        string $currency,
        int $grossMinor,
        int $feeMinor,
        int $refundMinor,
        int $adjustmentMinor,
        DateTimeImmutable $generatedAt,
    ): self {
        $payable = max(0, $grossMinor - $feeMinor - $refundMinor - $adjustmentMinor);

        return new self(
            0,
            $creatorId,
            $periodStart,
            $periodEnd,
            $currency,
            $grossMinor,
            $feeMinor,
            $refundMinor,
            $adjustmentMinor,
            $payable,
            $generatedAt,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) ($row['id'] ?? 0),
            (int) ($row['creator_id'] ?? 0),
            new DateTimeImmutable((string) ($row['period_start'] ?? 'now')),
            new DateTimeImmutable((string) ($row['period_end'] ?? 'now')),
            (string) ($row['currency'] ?? ''),
            (int) ($row['gross_minor'] ?? 0),
            (int) ($row['fee_minor'] ?? 0),
            (int) ($row['refund_minor'] ?? 0),
            (int) ($row['adjustment_minor'] ?? 0),
            (int) ($row['payable_minor'] ?? 0),
            isset($row['generated_at']) && $row['generated_at'] !== null
                ? new DateTimeImmutable((string) $row['generated_at']) : null,
        );
    }

    /** @return array<string, mixed> ViewModel-safe payload */
    public function toArray(): array
    {
        return [
            'id'              => $this->id,
            'creator_id'      => $this->creatorId,
            'period_start'    => $this->periodStart->format('Y-m-d'),
            'period_end'      => $this->periodEnd->format('Y-m-d'),
            'currency'        => $this->currency,
            'gross_minor'     => $this->grossMinor,
            'fee_minor'       => $this->feeMinor,
            'refund_minor'    => $this->refundMinor,
            'adjustment_minor' => $this->adjustmentMinor,
            'payable_minor'   => $this->payableMinor,
            'generated_at'    => $this->generatedAt?->format('Y-m-d H:i:s'),
        ];
    }
}
