<?php

declare(strict_types=1);

namespace Modules\Localization\Domain\Exceptions;

use RuntimeException;

/**
 * The freshest snapshot for the pair is OUTSIDE its effective window —
 * the operator-entered window expired (DEC-022: "a snapshot is usable
 * only inside its effective window"). Typed fail-closed; the operator
 * records a fresh snapshot — never a silent fallback to the stale rate.
 */
final class StaleFxRate extends RuntimeException
{
    public static function forPair(string $base, string $quote, string $expiredAt): self
    {
        return new self(sprintf(
            'The freshest FX snapshot for %s/%s expired at %s — a fresh rate must be recorded.',
            strtoupper($base),
            strtoupper($quote),
            $expiredAt,
        ));
    }
}
