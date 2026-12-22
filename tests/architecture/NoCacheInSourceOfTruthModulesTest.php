<?php

declare(strict_types=1);

namespace Tests\Architecture;

use Tests\Support\TestCase;

/**
 * Guardrail (PRD §15.2 cache rules, Phase-6): the cache must NEVER become a
 * source of truth for payment state, order ownership, entitlements, or the
 * append-only ledger. Those modules therefore may not reference the
 * cache-aside kernel or the framework cache service AT ALL — not for
 * reads, not for writes, not even "harmless" memoization (a stale
 * entitlement grant is a security finding, not a performance trade).
 *
 * Static token scan (same house style as NoRawDbCallsInApplicationQueriesTest);
 * the positive-direction caching behavior is covered by CacheAsideTest and
 * CacheAsideInvalidationTest.
 *
 * @covers PRD §15.2 (cache never becomes source of truth)
 */
final class NoCacheInSourceOfTruthModulesTest extends TestCase
{
    /**
     * The modules whose state is a source of truth by PRD §15.2:
     * payment state, order ownership, entitlement grants, the ledger —
     * and review rows (moderation evidence; ADR-0026).
     */
    private const SOURCE_OF_TRUTH_MODULES = [
        'Payment',
        'Order',
        'Delivery',
        'Finance',
        'Promotion',
        'Engagement',
    ];

    /** @var array<string, string> forbidden token => label */
    private const FORBIDDEN = [
        'CacheAside'       => 'cache-aside kernel reference',
        "service('cache')" => 'framework cache service resolution',
        'service("cache")' => 'framework cache service resolution',
        'cache()'          => 'cache() helper call',
    ];

    public function testSourceOfTruthModulesNeverTouchTheCache(): void
    {
        $violations = [];

        foreach (self::SOURCE_OF_TRUTH_MODULES as $module) {
            $files = glob(ROOTPATH . 'modules/' . $module . '/**/*.php') ?: [];

            $this->assertNotEmpty(
                $files,
                sprintf('%s module must exist for the guard to scan', $module),
            );

            foreach (array_merge($files, glob(ROOTPATH . 'modules/' . $module . '/*.php') ?: []) as $file) {
                $content = (string) file_get_contents($file);

                foreach (self::FORBIDDEN as $needle => $label) {
                    if (str_contains($content, $needle)) {
                        $violations[] = sprintf('%s: %s (%s)', $file, $label, $needle);
                    }
                }
            }
        }

        $this->assertSame(
            [],
            $violations,
            "Payment/Order/Entitlement/Ledger state must never touch the cache:\n" . implode("\n", $violations),
        );
    }
}
