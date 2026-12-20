<?php

declare(strict_types=1);

namespace Tests\Common\Cache;

use Common\Cache\CacheAside;
use Tests\Support\TestCase;

/**
 * Kernel contract of the Phase-6 cache-aside (PRD §15.2):
 *
 *   - namespaced + VERSIONED keys (a namespace version bump orphans every
 *     entry written under the previous version);
 *   - loader runs ONCE per miss and the entry is served on the next read;
 *   - invalidate() forces recomputation on the next read;
 *   - a null loader result is NEVER cached (get() cannot distinguish a
 *     stored null from a miss);
 *   - the disabled lane passes straight through to the loader;
 *   - flush() clears entries AND version counters.
 *
 * Runs over the framework MockCache (injected fresh by CIUnitTestCase per
 * test — no cross-test bleed); production uses the file handler today and
 * the owner-deployed Redis swap per ADR-0018, both behind the same
 * CacheInterface, so the contract is handler-independent.
 *
 * @covers PRD §15.2 (cache-aside rules)
 */
final class CacheAsideTest extends TestCase
{
    private const NS = 'kernel.test';

    protected function setUp(): void
    {
        parent::setUp();

        CacheAside::enable();
    }

    protected function tearDown(): void
    {
        CacheAside::disable();
        CacheAside::reset();

        parent::tearDown();
    }

    public function testMissComputesStoresAndSecondReadIsServedFromCache(): void
    {
        $calls = 0;

        $loader = function () use (&$calls): array {
            $calls++;

            return ['value' => 'computed'];
        };

        $first = CacheAside::remember(self::NS, 'item', $loader);
        $second = CacheAside::remember(self::NS, 'item', $loader);

        self::assertSame(['value' => 'computed'], $first);
        self::assertSame(['value' => 'computed'], $second);
        self::assertSame(1, $calls, 'the second read must be served from the cache, not the loader');
    }

    public function testInvalidateForcesRecomputeOnNextRead(): void
    {
        $calls = 0;
        $loader = function () use (&$calls): array {
            $calls++;

            return ['n' => $calls];
        };

        CacheAside::remember(self::NS, 'item', $loader);
        CacheAside::remember(self::NS, 'item', $loader);
        self::assertSame(1, $calls);

        CacheAside::invalidate(self::NS);

        $after = CacheAside::remember(self::NS, 'item', $loader);
        self::assertSame(2, $calls, 'the version bump must force recomputation');
        self::assertSame(['n' => 2], $after);
    }

    public function testVersionBumpOrphansTheOldEntryNotTheNextOne(): void
    {
        CacheAside::remember(self::NS, 'item', fn (): array => ['generation' => 'one']);
        CacheAside::invalidate(self::NS);
        CacheAside::remember(self::NS, 'item', fn (): array => ['generation' => 'two']);

        // The v0 entry is still in the store, but the key resolution
        // carries v1 — the old entry is unreachable and expires by TTL.
        CacheAside::invalidate(self::NS);
        $third = CacheAside::remember(self::NS, 'item', fn (): array => ['generation' => 'three']);

        self::assertSame(['generation' => 'three'], $third);
    }

    public function testNamespacesAreIsolated(): void
    {
        CacheAside::remember(self::NS, 'item', fn (): array => ['from' => 'first']);
        CacheAside::remember('kernel.other', 'item', fn (): array => ['from' => 'second']);

        CacheAside::invalidate('kernel.other');

        $first = CacheAside::remember(self::NS, 'item', fn (): array => ['from' => 'stale?']);
        self::assertSame(['from' => 'first'], $first, 'invalidating another namespace must not touch this one');
    }

    public function testNullLoaderResultIsNeverCached(): void
    {
        $calls = 0;
        $loader = function () use (&$calls): ?array {
            $calls++;

            return null;
        };

        self::assertNull(CacheAside::remember(self::NS, 'absent', $loader));
        self::assertNull(CacheAside::remember(self::NS, 'absent', $loader));

        self::assertSame(2, $calls, 'a null result must never be pinned as a cache entry');
    }

    public function testDisabledLanePassesStraightThrough(): void
    {
        CacheAside::disable();

        $calls = 0;
        $loader = function () use (&$calls): array {
            $calls++;

            return ['direct' => true];
        };

        $first = CacheAside::remember(self::NS, 'item', $loader);
        $second = CacheAside::remember(self::NS, 'item', $loader);

        self::assertSame(['direct' => true], $first);
        self::assertSame(['direct' => true], $second);
        self::assertSame(2, $calls, 'the disabled lane never caches');

        CacheAside::enable();
        self::assertSame(0, service('cache')->deleteMatching('fm.*'), 'no entries may be written while disabled');
    }

    public function testFlushClearsEntriesAndVersionCounters(): void
    {
        CacheAside::remember(self::NS, 'a', fn (): array => ['a']);
        CacheAside::remember(self::NS, 'b', fn (): array => ['b']);
        CacheAside::invalidate(self::NS);

        CacheAside::flush();

        self::assertSame([], service('cache')->getCacheInfo(), 'flush must clear entries and version keys');

        $calls = 0;
        CacheAside::remember(self::NS, 'a', function () use (&$calls): array {
            $calls++;

            return ['fresh'];
        });

        self::assertSame(1, $calls, 'a flushed namespace recomputes from scratch (version reset)');
    }

    public function testScalarAndListValuesRoundTrip(): void
    {
        self::assertSame('site-name', CacheAside::remember(self::NS, 'str', fn (): string => 'site-name'));
        self::assertSame(42, CacheAside::remember(self::NS, 'int', fn (): int => 42));
        self::assertSame(['a', 'b'], CacheAside::remember(self::NS, 'list', fn (): array => ['a', 'b']));
        self::assertSame(1.5, CacheAside::remember(self::NS, 'float', fn (): float => 1.5));
    }

    public function testSuffixIsSanitizedIntoTheKey(): void
    {
        $value = CacheAside::remember(self::NS, 'weird suffix/with spaces', fn (): array => ['ok' => true]);

        self::assertSame(['ok' => true], $value);

        // The sanitized suffix round-trips as the SAME cache identity.
        self::assertSame(
            $value,
            CacheAside::remember(self::NS, 'weird suffix/with spaces', fn (): array => ['ok' => false]),
        );
    }
}
