<?php

declare(strict_types=1);

namespace Tests\Support\Content;

use Common\Time\Clock;
use DateTimeImmutable;

/**
 * Deterministic clock for Content lanes (D05-BUILD-01) — the CNT-001
 * visibility gate is time-dependent (published_at <= NOW()); the
 * fixed now pins both sides of the publication edge (the Localization
 * FixedClock recipe).
 */
final class FixedClock implements Clock
{
    public function __construct(private readonly string $now = '2027-01-02 12:00:00')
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
