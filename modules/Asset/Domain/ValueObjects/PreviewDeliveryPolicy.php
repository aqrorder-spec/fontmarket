<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\ValueObjects;

use Modules\Asset\Config\AssetRules;

/**
 * The preview delivery policy (S3-M07 / AST-S3-09 delivery half):
 * the CORS allowlist + the cache/MIME facts for the PUBLIC preview
 * route.
 *
 * The allowlist is DENY-ALL by default (empty list): the owner
 * configures the storefront/CDN origins through the environment
 * (ASSET.PREVIEW_CORS_ORIGINS, comma-separated). A matched origin
 * echoes in Access-Control-Allow-Origin — never a wildcard, never
 * credentials. The immutable cache posture applies ONLY to the
 * content-addressed public derivative (the master's private posture
 * is untouched, S3-M04).
 *
 * @covers S3-M07
 */
final class PreviewDeliveryPolicy
{
    /**
     * @param list<string> $allowedOrigins exact-match allowed origins (deny-all when empty)
     */
    public function __construct(
        public readonly array $allowedOrigins,
        public readonly string $cacheControl = AssetRules::PREVIEW_CACHE_CONTROL,
        public readonly string $mimeType = AssetRules::PREVIEW_DELIVERY_MIME,
    ) {
    }

    /**
     * The deploy posture: the CORS allowlist from the environment
     * (ASSET.PREVIEW_CORS_ORIGINS, comma-separated) — empty/unset is
     * the deny-all cross-origin posture.
     */
    public static function fromEnvironment(): self
    {
        $raw = $_ENV['ASSET.PREVIEW_CORS_ORIGINS'] ?? $_SERVER['ASSET.PREVIEW_CORS_ORIGINS'] ?? getenv('ASSET.PREVIEW_CORS_ORIGINS');

        if ($raw === false || $raw === null || trim((string) $raw) === '') {
            return new self([]);
        }

        $origins = array_values(array_filter(
            array_map(static fn (string $origin): string => trim($origin), explode(',', (string) $raw)),
            static fn (string $origin): bool => $origin !== '',
        ));

        return new self($origins);
    }

    /** Exact-match origin check (no wildcard semantics). */
    public function originAllowed(?string $origin): bool
    {
        if ($origin === null || $origin === '') {
            return false;
        }

        return in_array($origin, $this->allowedOrigins, true);
    }

    /**
     * The Access-Control-Allow-Origin header decision: the ECHO of the
     * matched origin, null otherwise (a disallowed or absent Origin
     * header gets NO header at all).
     */
    public function allowedOriginHeaderFor(?string $origin): ?string
    {
        if (! $this->originAllowed($origin)) {
            return null;
        }

        return $origin;
    }

    /**
     * S3-M14: the Vary directive the CORS-dependent answer must carry —
     * MERGED with any existing Vary values, never clobbered: the
     * decision depends on the request Origin whether the current origin
     * is allowed or not, so a shared cache must key on Origin (the
     * cache-mixing of CORS decisions across origins is the exact shape
     * the directive prevents). No duplicates: an already
     * Origin-dependent Vary is returned untouched.
     */
    public function varyWithOrigin(?string $existingVary): string
    {
        $values = [];

        foreach (explode(',', (string) $existingVary) as $value) {
            $value = trim($value);

            if ($value !== '') {
                $values[] = $value;
            }
        }

        if (! in_array('Origin', $values, true)) {
            $values[] = 'Origin';
        }

        return implode(', ', $values);
    }
}
