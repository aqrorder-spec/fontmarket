<?php

declare(strict_types=1);

namespace Common\Cache;

use CodeIgniter\Cache\CacheInterface;

/**
 * Cache-aside kernel (PRD §15.2, Phase-6): namespaced + versioned keys
 * over the framework cache service (file handler for the MVP baseline,
 * Redis swap for production per ADR-0018 — the app never talks to a
 * cache backend directly).
 *
 * Key layout (all keys carry the "fm." prefix):
 *
 *   entry:    fm.{namespace}.v{version}.{suffix}
 *   version:  fm.{namespace}.ver          (raw int, incremented on writes)
 *
 * A namespace version bump is THE invalidation: every entry key embeds
 * the version it was written under, so a bump orphans all previous
 * entries instantly (they expire by TTL — the store never holds more
 * than one stale generation).
 *
 * Contract (each seam caches ViewModel-safe arrays or scalars — never
 * entities, never DTO objects — so entries stay serialize-portable
 * across handlers; a null loader result is NEVER cached: get() cannot
 * distinguish a stored null from a miss, so null reads always re-run
 * the bounded query — absent slugs/profiles must not be pinned).
 *
 * Test-lane posture: the cache lane is DISABLED under the testing
 * environment by default. Rationale: fixtures stage rows directly
 * against the database (bypassing the write commands that carry
 * invalidation), so a shared in-process cache would serve stale
 * projections between stages — the render-path budget tests seed
 * 1/10/max rows BETWEEN requests of the same test. Cache behavior
 * parity is instead proven by tests/unit/Common/Cache/CacheAsideTest
 * (kernel contract over the framework MockCache) and
 * tests/feature/Common/CacheAsideInvalidationTest (opt-in enable lane:
 * DB-statement-count evidence that a second read is served from the
 * cache and a write command recomputes it).
 */
final class CacheAside
{
    /**
     * Shared key prefix (defensive namespace on shared handlers).
     */
    private const PREFIX = 'fm.';

    /**
     * Enabled flag (null = not yet resolved from the environment).
     */
    private static ?bool $enabled = null;

    /**
     * @param callable $loader bounded read that produces the value
     *
     * @return mixed the cached or freshly loaded value
     */
    public static function remember(string $namespace, string $suffix, callable $loader, ?int $ttl = null): mixed
    {
        if (! self::enabled()) {
            return $loader();
        }

        $cache  = self::cache();
        $key    = self::entryKey($namespace, $suffix);

        $cached = $cache->get($key);

        if ($cached !== null) {
            return $cached;
        }

        $value = $loader();

        if ($value !== null) {
            $cache->save($key, $value, $ttl ?? CacheNamespaces::ttlFor($namespace));
        }

        return $value;
    }

    /**
     * Invalidate namespaces after a write commits: bump each namespace
     * version, orphaning every entry written under the previous one.
     */
    public static function invalidate(string ...$namespaces): void
    {
        if (! self::enabled()) {
            return;
        }

        $cache = self::cache();

        foreach ($namespaces as $namespace) {
            $cache->increment(self::versionKey($namespace));
        }
    }

    /**
     * Flush every kernel entry + version (test seam; file handler also
     * supports deleteMatching for owner-side ops tooling).
     */
    public static function flush(): void
    {
        if (! self::enabled()) {
            return;
        }

        self::cache()->deleteMatching(self::PREFIX . '*');
    }

    /**
     * Explicit lane control (cache tests opt in; restores the testing
     * default on tear-down).
     */
    public static function enable(): void
    {
        self::$enabled = true;
    }

    public static function disable(): void
    {
        self::$enabled = false;
    }

    public static function enabled(): bool
    {
        if (self::$enabled === null) {
            self::$enabled = self::defaultEnabled();
        }

        return self::$enabled;
    }

    /**
     * Reset the resolved flag (test seam: a later enable()/disable() call
     * re-resolves from the environment).
     */
    public static function reset(): void
    {
        self::$enabled = null;
    }

    private static function defaultEnabled(): bool
    {
        $environment = defined('ENVIRONMENT') ? (string) ENVIRONMENT : 'production';

        return $environment !== 'testing';
    }

    private static function entryKey(string $namespace, string $suffix): string
    {
        $suffix = preg_replace('/[^a-zA-Z0-9.\-_]/', '-', $suffix) ?? 'key';

        return self::PREFIX . $namespace . '.v' . self::version($namespace) . '.' . $suffix;
    }

    private static function versionKey(string $namespace): string
    {
        return self::PREFIX . $namespace . '.ver';
    }

    private static function version(string $namespace): int
    {
        $version = self::cache()->get(self::versionKey($namespace));

        return is_int($version) ? $version : 0;
    }

    private static function cache(): CacheInterface
    {
        $cache = service('cache');

        if (! $cache instanceof CacheInterface) {
            throw new \RuntimeException('CacheAside requires the framework cache service.');
        }

        return $cache;
    }

    private function __construct()
    {
    }
}
