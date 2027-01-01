<?php

declare(strict_types=1);

namespace Tests\Support\Localization;

use Common\Time\Clock;
use DateTimeImmutable;

/**
 * Deterministic clock for Localization lanes (D06-BUILD-01) — the FX
 * window semantics are time-dependent; the fixed now pins both sides of
 * every window edge (the Payment FixedClock recipe).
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
