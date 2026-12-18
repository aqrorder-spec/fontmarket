<?php

declare(strict_types=1);

namespace Tests\Support\Analytics;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Deterministic clock for the Analytics unit lane. PruneAnalytics takes
 * its "now" as a constructor-injected DateTimeImmutable, so tests pass
 * FixedClock::at(...)->now() (mirrors the other modules' FixedClock fakes).
 */
final class FixedClock
{
    private function __construct(private readonly DateTimeImmutable $now)
    {
    }

    public static function at(string $datetime, string $timezone = 'UTC'): self
    {
        return new self(new DateTimeImmutable($datetime, new DateTimeZone($timezone)));
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}
