<?php

declare(strict_types=1);

namespace Modules\Localization\Domain\Exceptions;

use RuntimeException;

/**
 * No snapshot row exists for the pair at the resolve time — the typed
 * fail-closed refusal; the consumer retries or surfaces its own generic
 * state, never a silent fallback (DEC-022).
 */
final class MissingFxRate extends RuntimeException
{
    public static function forPair(string $base, string $quote): self
    {
        return new self(sprintf(
            'No FX snapshot is effective for %s/%s at the resolve time — a rate must be recorded before this pair is used.',
            strtoupper($base),
            strtoupper($quote),
        ));
    }
}
