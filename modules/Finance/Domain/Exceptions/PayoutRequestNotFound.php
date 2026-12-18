<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Exceptions;

use RuntimeException;

/**
 * Payout request row not found (approve/process targets).
 *
 * @covers FIN-004 FIN-005
 */
final class PayoutRequestNotFound extends RuntimeException
{
    public static function forId(int $payoutRequestId): self
    {
        return new self(sprintf('Payout request #%d was not found.', $payoutRequestId));
    }
}
