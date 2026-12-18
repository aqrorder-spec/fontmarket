<?php

declare(strict_types=1);

namespace Modules\Finance\Application\DTO;

/**
 * Platform-wide per-currency totals for a period (admin finance overview,
 * FIN-003). Payable here = gross - fee - refund - adjustment (pre-payout
 * earned balance); paid-out is surfaced separately as payoutMinor.
 *
 * @covers FIN-003
 */
final class FinanceTotals
{
    public function __construct(
        public readonly string $currency,
        public readonly int $grossMinor,
        public readonly int $feeMinor,
        public readonly int $refundMinor,
        public readonly int $adjustmentMinor,
        public readonly int $payableMinor,
        public readonly int $payoutMinor,
    ) {
    }

    /**
     * @param array<string, mixed> $row aggregate row per currency
     */
    public static function fromRow(array $row): self
    {
        $gross     = (int) ($row['gross_minor'] ?? 0);
        $fee       = (int) ($row['fee_minor'] ?? 0);
        $refund    = (int) ($row['refund_minor'] ?? 0);
        $adjustment = (int) ($row['adjustment_minor'] ?? 0);

        return new self(
            (string) ($row['currency'] ?? ''),
            $gross,
            $fee,
            $refund,
            $adjustment,
            max(0, $gross - $fee - $refund - $adjustment),
            (int) ($row['payout_minor'] ?? 0),
        );
    }

    /** @return array<string, mixed> ViewModel-safe payload */
    public function toArray(): array
    {
        return [
            'currency'        => $this->currency,
            'gross_minor'     => $this->grossMinor,
            'fee_minor'       => $this->feeMinor,
            'refund_minor'    => $this->refundMinor,
            'adjustment_minor' => $this->adjustmentMinor,
            'payable_minor'   => $this->payableMinor,
            'payout_minor'    => $this->payoutMinor,
        ];
    }
}
