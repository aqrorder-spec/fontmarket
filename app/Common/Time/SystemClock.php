<?php

declare(strict_types=1);

namespace Common\Time;

use DateTimeImmutable;
use DateTimeZone;

final class SystemClock implements Clock
{
    private readonly DateTimeZone $utc;

    public function __construct()
    {
        $this->utc = new DateTimeZone('UTC');
    }

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', $this->utc);
    }

    public function nowString(): string
    {
        return $this->now()->format('Y-m-d H:i:s');
    }
}
