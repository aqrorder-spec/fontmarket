<?php

declare(strict_types=1);

namespace Modules\Order\Domain\Exceptions;

use RuntimeException;

/**
 * PM5-REM-01 (PM-AUD-05 finding PM5-PRO-02): the idempotent replay is
 * payload-aware. A known idempotency key that belongs to an order with a
 * DIFFERENT buyer or different money is refused — never silently answered
 * with the original (the message is buyer-safe: no internals).
 */
final class OrderIdempotencyConflict extends RuntimeException
{
    public static function forKey(string $idempotencyKey): self
    {
        return new self(sprintf(
            'Idempotency key "%s" already belongs to an order with different contents.',
            $idempotencyKey,
        ));
    }
}
