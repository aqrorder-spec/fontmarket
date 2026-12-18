<?php

declare(strict_types=1);

namespace Tests\Support\License;

use Common\Time\Clock;
use DateTimeImmutable;

/**
 * Deterministic clock for License feature/integration/unit lanes
 * (Common\Time\Clock seam): fixed "now" so status_changed_at /
 * occurred_at / granted timestamps are stable under assertion.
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
