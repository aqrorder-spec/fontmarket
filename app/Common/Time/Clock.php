<?php

declare(strict_types=1);

namespace Common\Time;

use DateTimeImmutable;

interface Clock
{
    public function now(): DateTimeImmutable;

    /** "YYYY-MM-DD HH:MM:SS" for CI4 datetime casts. */
    public function nowString(): string;
}
