<?php

declare(strict_types=1);

namespace Modules\Localization\Domain;

use Modules\Localization\Domain\Exceptions\InvalidFxRate;

/**
 * FX-rate precision policy (DEC-022 ratified 2027-01-02; PRD §6.9).
 *
 * A rate is carried as rate_scaled = rate × 10^RATE_SCALE — an EXACT
 * integer on every engine (the Money discipline applied to the rate
 * itself: a DECIMAL column would ride SQLite NUMERIC affinity into REAL
 * float loss; PRD §6.9 bans floats). Parsing is pure string math — no
 * float ever touches the value: a rate with at most RATE_SCALE fraction
 * digits shifts into an integer by string concatenation.
 *
 * The pair rule (base ≠ quote, both inside the closed IDR/USD set per
 * ADR-0024) lives in the commands/queries — this class owns the number.
 */
final class FxRatePolicy
{
    /** Fixed decimal scale of every stored rate (10 digits). */
    public const RATE_SCALE = 10;

    /** Accepts '15', '15.5', '0.0001234567' — at most 10 fraction digits. */
    private const RATE_PATTERN = '/^\d{1,8}(?:\.\d{1,10})?$/';

    /**
     * @throws InvalidFxRate malformed rate, zero, or scale overflow
     */
    public static function parseScaled(string $rate): int
    {
        $rate = trim($rate);

        if (preg_match(self::RATE_PATTERN, $rate) !== 1) {
            throw InvalidFxRate::forRate($rate);
        }

        // Pure string math: split, pad, concatenate — never a float.
        $parts = explode('.', $rate);
        $whole = $parts[0];
        $fraction = str_pad($parts[1] ?? '', self::RATE_SCALE, '0');

        $scaled = (int) ($whole . $fraction);

        if ($scaled <= 0) {
            throw InvalidFxRate::forRate($rate);
        }

        return $scaled;
    }

    /**
     * Formats a scaled rate back to its exact decimal string (the input
     * form round-trips: trailing fraction zeros are preserved only when
     * they were there — rtrim + conditional dot, never a float).
     */
    public static function formatScaled(int $scaled): string
    {
        $text = str_pad((string) $scaled, self::RATE_SCALE + 1, '0', STR_PAD_LEFT);
        $whole = substr($text, 0, -self::RATE_SCALE);
        $fraction = rtrim(substr($text, -self::RATE_SCALE), '0');

        return $fraction === '' ? $whole : $whole . '.' . $fraction;
    }
}
