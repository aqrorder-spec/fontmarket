<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Exceptions;

use RuntimeException;

/**
 * Processing an approved payout would overdraw the creator's ledger
 * payable (F-05, financial P0 wave): refunds/adjustments dropped the
 * payable below the currently-active payout reservations after the
 * request was accepted. Processing REFUSES — the request stays
 * approved for ops resolution (reject to release the reservation, or
 * await new earnings); the ledger is never overdrawn.
 *
 * @covers FIN-005 F-05
 */
final class PayoutOverdrawn extends RuntimeException
{
    public function __construct(
        public readonly int $creatorId,
        public readonly string $currency,
        public readonly int $payableMinor,
        public readonly int $reservedMinor,
    ) {
        parent::__construct(sprintf(
            'Processing the payout reservations of creator #%d would overdraw the ledger payable '
            . '(%d %s payable < %d %s reserved). The request stays approved for ops resolution.',
            $creatorId,
            $payableMinor,
            $currency,
            $reservedMinor,
            $currency,
        ));
    }
}
