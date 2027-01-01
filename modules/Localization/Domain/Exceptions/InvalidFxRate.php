<?php

declare(strict_types=1);

namespace Modules\Localization\Domain\Exceptions;

use RuntimeException;

/**
 * Malformed FX input (rate, window, or source label) — the command's own
 * validation refusal, never a framework 500 (DEC-022's fail-closed rule).
 */
final class InvalidFxRate extends RuntimeException
{
    public static function forRate(string $rate): self
    {
        return new self(sprintf(
            'The FX rate %s is invalid: a positive decimal with at most 10 fraction digits is required.',
            $rate === '' ? '(empty)' : '"' . $rate . '"',
        ));
    }

    public static function forWindow(string $reason): self
    {
        return new self('The FX snapshot window is invalid: ' . $reason);
    }

    public static function forSource(string $source): self
    {
        return new self('The FX snapshot source label is invalid: 1..64 characters are required.');
    }
}
