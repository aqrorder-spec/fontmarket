<?php

declare(strict_types=1);

namespace Tests\Support\Admin;

use Common\Time\Clock;
use DateTimeImmutable;

/**
 * Deterministic clock for the Admin unit lane (deterministic-time seam of
 * tests/_support/TestCase.php, Finance FixedClock precedent). Defaults to
 * the 2026-12-18 "now" used across the project's authored tests.
 */
final class FixedClock implements Clock
{
    private readonly DateTimeImmutable $now;

    public function __construct(?DateTimeImmutable $now = null)
    {
        $this->now = $now ?? new DateTimeImmutable('2026-12-18 12:00:00');
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function nowString(): string
    {
        return $this->now->format('Y-m-d H:i:s');
    }
}
