<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Exceptions;

use RuntimeException;

/**
 * Payout amount exceeds the creator's current payable balance
 * (invariant 10: a payout request can never exceed earnings minus fees,
 * refunds, adjustments and previous payouts).
 *
 * @covers FIN-004
 */
final class PayoutExceedsPayable extends RuntimeException
{
    public static function forAmount(int $amountMinor, int $payableMinor, string $currency): self
    {
        return new self(sprintf(
            'Payout amount %d %s exceeds the creator payable balance of %d %s.',
            $amountMinor,
            $currency,
            $payableMinor,
            $currency,
        ));
    }
}
