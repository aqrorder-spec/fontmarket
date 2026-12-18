<?php

declare(strict_types=1);

namespace Tests\Support\Finance;

use Common\Time\Clock;
use DateTimeImmutable;

/**
 * Deterministic clock for Finance module tests (Common\Time\Clock seam)
 * — mirrors the Order/Catalog/Search FixedClock helpers.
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
