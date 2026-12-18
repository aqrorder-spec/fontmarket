<?php

declare(strict_types=1);

namespace Tests\Support\Delivery;

use Common\Time\Clock;

/**
 * Deterministic clock (unit lane): one fixed wall-clock moment, the same
 * naive string CI4 datetime casts expect.
 */
final class FixedClock implements Clock
{
    public function __construct(
        private readonly string $now = '2026-12-18 10:00:00',
    ) {
    }

    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->now, new \DateTimeZone('UTC'));
    }

    public function nowString(): string
    {
        return $this->now;
    }
}
