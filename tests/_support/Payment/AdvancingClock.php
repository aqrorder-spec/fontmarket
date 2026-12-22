<?php

declare(strict_types=1);

namespace Tests\Support\Payment;

use Common\Time\Clock;
use DateTimeImmutable;

/**
 * Advance-able clock for PayPal adapter tests (OAuth token expiry
 * windows need time to move; FixedClock cannot).
 */
final class AdvancingClock implements Clock
{
    private int $timestamp;

    public function __construct(string $start = '2026-12-22 00:00:00')
    {
        $this->timestamp = (new DateTimeImmutable($start, new \DateTimeZone('UTC')))->getTimestamp();
    }

    public function advance(int $seconds): void
    {
        $this->timestamp += $seconds;
    }

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('@' . $this->timestamp);
    }

    public function nowString(): string
    {
        return $this->now()->format('Y-m-d H:i:s');
    }
}
