<?php

declare(strict_types=1);

namespace Modules\License\Domain\Exceptions;

use RuntimeException;

/**
 * Thrown when an entitlement status input is not a known EntitlementStatus
 * case (LIC-005: the machine is active|revoked — anything else is rejected
 * before TransitionGuard runs).
 *
 * @covers LIC-005
 */
final class InvalidEntitlementStatus extends RuntimeException
{
    /** @param list<string> $known */
    public static function forValue(string $value, array $known): self
    {
        return new self(sprintf(
            'Unknown entitlement status "%s" (known: %s).',
            $value,
            implode(', ', $known),
        ));
    }
}
