<?php

declare(strict_types=1);

namespace Modules\Localization\Domain\Locale;

use Common\Money\Money;

/**
 * Per-locale formatting (DEC-023): money/number/date rendering through
 * intl, per the repository's existing money_fmt discipline — formatting
 * is presentation only; persistence is exact minor units everywhere
 * (ADR-0024). Locales outside the closed set fall back to the 'en'
 * renderer, deterministically.
 */
final class LocaleFormatter
{
    public function formatMoney(Money $money, string $locale): string
    {
        $formatter = \NumberFormatter::create(
            SupportedLocales::isSupported($locale) ? $locale : SupportedLocales::FALLBACK,
            \NumberFormatter::CURRENCY,
        );

        // intl's formatCurrency takes a float — presentation ONLY (ADR-0024:
        // persistence and arithmetic stay exact minor-unit integers; the
        // 2-decimal display form is float64-safe).
        return $formatter->formatCurrency((float) $money->toDecimalString(), $money->currency);
    }

    public function formatDate(string $isoDate, string $locale): string
    {
        $formatter = \IntlDateFormatter::create(
            SupportedLocales::isSupported($locale) ? $locale : SupportedLocales::FALLBACK,
            \IntlDateFormatter::LONG,
            \IntlDateFormatter::NONE,
        );

        return $formatter->format(new \DateTimeImmutable($isoDate)) ?: $isoDate;
    }
}
