<?php

declare(strict_types=1);

namespace Modules\Localization\Domain\Exceptions;

use RuntimeException;

/**
 * The (base, quote) pair is outside the marketplace's closed currency set
 * (ADR-0024) or is a self-pair — the typed fail-closed refusal; never a
 * silent fallback (DEC-022, WO §5.1).
 */
final class UnsupportedFxPair extends RuntimeException
{
    public static function forPair(string $base, string $quote): self
    {
        return new self(sprintf(
            'The FX pair %s/%s is unsupported: both currencies must be in the closed marketplace set (ADR-0024) and base must differ from quote.',
            strtoupper($base),
            strtoupper($quote),
        ));
    }
}
