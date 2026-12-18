<?php

declare(strict_types=1);

namespace Modules\License\Domain\Exceptions;

use RuntimeException;

/**
 * Thrown when an entitlement id does not exist or is not visible to the
 * calling scope (LIC-004/005 flows: detail/receipt/status-change target
 * must exist and be buyer-owned for self-service reads; history is never
 * silently invented).
 *
 * @covers LIC-004 LIC-005
 */
final class EntitlementNotFound extends RuntimeException
{
    public static function forId(int $id): self
    {
        return new self(sprintf('Entitlement #%d was not found.', $id));
    }

    public static function forBuyer(int $buyerId, int $entitlementId): self
    {
        return new self(sprintf('Entitlement #%d was not found for buyer #%d.', $entitlementId, $buyerId));
    }
}
