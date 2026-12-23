<?php

declare(strict_types=1);

namespace Modules\Finance\Application\DTO;

/**
 * F-05 (financial P0 wave): the payout availability view — the ledger
 * payable, the ACTIVE payout reservations (requested|approved), and the
 * available-to-request amount, exposed separately so callers can never
 * mistake the ledger net for the immediately available balance while
 * active requests hold reservations.
 *
 * @covers FIN-004 F-05
 */
final class PayoutAvailabilityBreakdown
{
    public function __construct(
        /** Ledger-derived payable (credits - debits), clamped at >= 0. */
        public readonly int $payableMinor,
        /** SUM of requested|approved payout requests for the pair. */
        public readonly int $reservedMinor,
        /** payable - reserved, clamped at >= 0 (the request ceiling). */
        public readonly int $availableMinor,
        public readonly string $currency,
    ) {
    }

    /** @return array<string, int|string> */
    public function toArray(): array
    {
        return [
            'currency'         => $this->currency,
            'payable_minor'    => $this->payableMinor,
            'reserved_minor'   => $this->reservedMinor,
            'available_minor'  => $this->availableMinor,
        ];
    }
}
