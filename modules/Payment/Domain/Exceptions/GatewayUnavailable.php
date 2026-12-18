<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Exceptions;

use RuntimeException;

/**
 * The selected provider adapter is unavailable or failed (PAY-002:
 * the domain never depends on an SDK — adapter outages surface here;
 * an unknown provider id on the webhook route surfaces here too).
 *
 * @covers PAY-002
 */
final class GatewayUnavailable extends RuntimeException
{
    public static function forProvider(string $provider): self
    {
        return new self(sprintf(
            'No payment gateway adapter is configured for provider "%s" (provider choice is DEC-006 TBD; default "fake").',
            $provider,
        ));
    }

    public static function forFailure(string $provider, string $reason): self
    {
        return new self(sprintf(
            'Payment gateway "%s" request failed: %s',
            $provider,
            $reason,
        ));
    }
}
