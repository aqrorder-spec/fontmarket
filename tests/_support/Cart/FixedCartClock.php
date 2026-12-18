<?php

declare(strict_types=1);

namespace Tests\Support\Cart;

use Common\Time\Clock;
use DateTimeImmutable;

/**
 * Deterministic clock for the Cart unit lane (Common\Time\Clock seam) —
 * the CleanupExpiredCarts cutoff and repository timestamp touches resolve
 * against this fixed instant.
 */
final class FixedCartClock implements Clock
{
    public function __construct(private readonly string $now = '2026-12-18 12:00:00')
    {
    }

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable($this->now, new \DateTimeZone('UTC'));
    }

    public function nowString(): string
    {
        return $this->now;
    }
}
