<?php

declare(strict_types=1);

namespace Tests\Support\Delivery;

use Modules\Delivery\Application\Contracts\DeliveryPolicyInterface;

/**
 * Fixed-value delivery policy double (SET-001 wave 4 lanes): the unit
 * lanes pin the attempt limit / TTL exactly like the pre-wave-4
 * constructor ints did (the live implementation is
 * SettingsBackedDeliveryPolicy — the settings-backed seam).
 */
final class FixedDeliveryPolicy implements DeliveryPolicyInterface
{
    public function __construct(
        private readonly int $attemptLimit = 0,
        private readonly int $ttlSeconds = 300,
    ) {
    }

    public function downloadAttemptLimit(): int
    {
        return $this->attemptLimit;
    }

    public function downloadUrlTtlSeconds(): int
    {
        return $this->ttlSeconds;
    }
}
