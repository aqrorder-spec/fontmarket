<?php

declare(strict_types=1);

namespace Tests\Support\Notification;

use Common\Time\Clock;
use DateTimeImmutable;

/**
 * Deterministic clock for Notification test lanes (Common\Time\Clock seam):
 * fixed "now" so lease / backoff / attempt timestamps are stable under
 * assertion (mirrors the License module's FixedClock).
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
