<?php

declare(strict_types=1);

namespace Modules\Localization\Domain\Locale;

/**
 * Accept-Language negotiation (DEC-023): deterministic resolve-then-
 * fallback — pick the highest-quality supported tag (ties: the earliest
 * position in the header wins), else fall back to 'en'. The primary
 * subtag carries the match ('id-ID' negotiates to 'id'); q=0 excludes.
 */
final class LocaleNegotiator
{
    public function negotiate(string $acceptLanguage): string
    {
        $candidates = [];

        $position = 0;
        foreach (explode(',', $acceptLanguage) as $part) {
            $part = trim($part);

            if ($part === '') {
                continue;
            }

            $quality = 1.0;
            $tag = $part;

            foreach (explode(';', $part) as $segment) {
                $segment = trim($segment);

                if (preg_match('/^q=([0-9.]+)$/i', $segment, $match) === 1) {
                    $quality = (float) $match[1];
                    $tag = trim(explode(';', $part)[0]);
                }
            }

            $tag = strtolower(trim($tag));

            if ($tag === '' || $quality <= 0.0) {
                continue; // q=0 is an explicit exclusion
            }

            $primary = explode('-', $tag)[0];

            if (SupportedLocales::isSupported($primary)) {
                $candidates[] = ['locale' => $primary, 'quality' => $quality, 'position' => $position];
            }

            $position++;
        }

        if ($candidates === []) {
            return SupportedLocales::FALLBACK;
        }

        usort($candidates, static function (array $a, array $b): int {
            if ($a['quality'] !== $b['quality']) {
                return $b['quality'] <=> $a['quality'];
            }

            return $a['position'] <=> $b['position'];
        });

        return $candidates[0]['locale'];
    }
}
