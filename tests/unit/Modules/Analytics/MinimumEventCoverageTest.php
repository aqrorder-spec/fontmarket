<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Analytics;

use FilesystemIterator;
use Modules\Analytics\Config\AnalyticsRules;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Support\TestCase;

/**
 * PRD §6.12 minimum-event emission gate (session-8 funnel batch): every
 * one of the 14 minimum analytics names must have an EMISSION SITE
 * outside the Analytics module itself — either
 *   (a) a domain-event class whose eventName() (the NAME_MAP key) is
 *       appended to the outbox by an emitting module, or
 *   (b) a direct recorder call at an emitting read/edge path
 *       (AnalyticsRules::NOT_DERIVABLE — the wave-6 seam).
 *
 * Static source scan (the NoRawDbCallsInApplicationQueriesTest house
 * style): the Analytics module's own files are EXCLUDED — a name that
 * only exists in Analytics rules/services is an UNWIRED name and fails
 * the gate. NameMapTest proves map reachability; THIS test proves the
 * emitting side EXISTS IN SOURCE — it is NOT runtime emission evidence
 * (PM-RIDER-01's correction of the gate's docblock overclaim, the
 * PM4-COV-01 carried note): the runtime emission lanes beside it
 * (AnalyticsWildcardWiringTest, the PM4-COV-01 emission lanes) carry
 * the execution half.
 *
 * @covers ANA-001 ANA-002
 */
final class MinimumEventCoverageTest extends TestCase
{
    public function testEveryMinimumNameHasAnEmissionSiteOutsideAnalytics(): void
    {
        $emitterSources = self::collectEmitterSources();

        $this->assertNotSame([], $emitterSources, 'Module sources must exist for the emission scan');

        foreach (AnalyticsRules::PRD_MINIMUM_NAMES as $minimum) {
            $needle = self::emissionNeedleFor($minimum);

            self::assertNotSame(
                '',
                $needle,
                sprintf('Minimum name "%s" is neither mapped, passthrough nor direct-recorded', $minimum),
            );

            $found = false;

            foreach ($emitterSources as $source) {
                if (str_contains($source, $needle)) {
                    $found = true;
                    break;
                }
            }

            self::assertTrue(
                $found,
                sprintf(
                    'PRD §6.12 minimum name "%s" has no emission site outside the Analytics module '
                    . '(looked for the literal "%s" in emitting-module sources).',
                    $minimum,
                    $needle,
                ),
            );
        }
    }

    /**
     * The literal an EMITTING module must carry: for NAME_MAP values the
     * domain event name (the eventName() return of the appended class);
     * for passthrough and direct-recorded names, the analytics name
     * itself.
     */
    private static function emissionNeedleFor(string $minimum): string
    {
        $domainName = array_search($minimum, AnalyticsRules::NAME_MAP, true);

        if (is_string($domainName)) {
            return $domainName;
        }

        return $minimum;
    }

    /**
     * @return list<string> file contents of every module EXCEPT Analytics
     */
    private static function collectEmitterSources(): array
    {
        $sources = [];
        $root    = ROOTPATH . 'modules';

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            $path = (string) $file->getPathname();

            if (str_contains($path, '/Analytics/') || ! str_ends_with($path, '.php')) {
                continue;
            }

            $sources[] = (string) file_get_contents($path);
        }

        return $sources;
    }
}
