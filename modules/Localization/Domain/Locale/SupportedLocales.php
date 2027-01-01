<?php

declare(strict_types=1);

namespace Modules\Localization\Domain\Locale;

/**
 * The closed locale set (DEC-023 ratified 2027-01-02): id + en at
 * launch — the PRD's two languages. Additional locales only by a future
 * verdict; the negotiator's deterministic fallback is 'en'.
 */
final class SupportedLocales
{
    public const ALL = ['id', 'en'];

    public const FALLBACK = 'en';

    public static function isSupported(string $locale): bool
    {
        return in_array(strtolower(trim($locale)), self::ALL, true);
    }
}
