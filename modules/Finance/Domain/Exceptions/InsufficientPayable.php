<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Exceptions;

use RuntimeException;

/**
 * Payout amount is below the configured minimum (FinanceRules::PAYOUT_MIN_MINOR
 * — TBD DEC-011, currently 0 = not enforced) or otherwise not payable now.
 *
 * @covers FIN-004
 */
final class InsufficientPayable extends RuntimeException
{
    public static function belowMinimum(int $amountMinor, int $minimumMinor, string $currency): self
    {
        return new self(sprintf(
            'Payout amount %d %s is below the minimum payout of %d %s.',
            $amountMinor,
            $currency,
            $minimumMinor,
            $currency,
        ));
    }

    public static function notPositive(int $amountMinor): self
    {
        return new self(sprintf('Payout amount must be positive minor units, got %d.', $amountMinor));
    }
}
