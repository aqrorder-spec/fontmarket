<?php

declare(strict_types=1);

namespace Tests\Support\Checkout;

use Common\Time\Clock;
use DateTimeImmutable;

/**
 * Deterministic clock for Checkout module tests (Common\Time\Clock seam)
 * — mirrors the Catalog/Cart/Order FixedClock helpers; the session TTL
 * window and listExpired cutoffs resolve against this fixed instant.
 */
final class FixedClock implements Clock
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
