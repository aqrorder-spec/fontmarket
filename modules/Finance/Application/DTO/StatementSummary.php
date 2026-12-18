<?php

declare(strict_types=1);

namespace Modules\Finance\Application\DTO;

use Modules\Finance\Domain\Entities\CreatorStatement;

/**
 * Creator-scoped statement summary row (FIN-003).
 *
 * @covers FIN-003
 */
final class StatementSummary
{
    public function __construct(
        public readonly int $id,
        public readonly int $creatorId,
        public readonly string $periodStart,
        public readonly string $periodEnd,
        public readonly string $currency,
        public readonly int $grossMinor,
        public readonly int $feeMinor,
        public readonly int $refundMinor,
        public readonly int $adjustmentMinor,
        public readonly int $payableMinor,
        public readonly ?string $generatedAt,
    ) {
    }

    public static function fromEntity(CreatorStatement $statement): self
    {
        return new self(
            $statement->id,
            $statement->creatorId,
            $statement->periodStart->format('Y-m-d'),
            $statement->periodEnd->format('Y-m-d'),
            $statement->currency,
            $statement->grossMinor,
            $statement->feeMinor,
            $statement->refundMinor,
            $statement->adjustmentMinor,
            $statement->payableMinor,
            $statement->generatedAt?->format('Y-m-d H:i:s'),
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
            (string) ($row['period_start'] ?? ''),
            (string) ($row['period_end'] ?? ''),
            (string) ($row['currency'] ?? ''),
            (int) ($row['gross_minor'] ?? 0),
            (int) ($row['fee_minor'] ?? 0),
            (int) ($row['refund_minor'] ?? 0),
            (int) ($row['adjustment_minor'] ?? 0),
            (int) ($row['payable_minor'] ?? 0),
            $row['generated_at'] ?? null,
        );
    }

    /** @return array<string, mixed> ViewModel-safe payload */
    public function toArray(): array
    {
        return [
            'id'              => $this->id,
            'creator_id'      => $this->creatorId,
            'period_start'    => $this->periodStart,
            'period_end'      => $this->periodEnd,
            'currency'        => $this->currency,
            'gross_minor'     => $this->grossMinor,
            'fee_minor'       => $this->feeMinor,
            'refund_minor'    => $this->refundMinor,
            'adjustment_minor' => $this->adjustmentMinor,
            'payable_minor'   => $this->payableMinor,
            'generated_at'    => $this->generatedAt,
        ];
    }
}
