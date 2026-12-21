<?php

declare(strict_types=1);

namespace Tests\Support\Explain;

use PHPUnit\Framework\Assert;
use RuntimeException;

/**
 * Driver-portable EXPLAIN index-usage assertions — the shared core of the
 * suite-produced EXPLAIN evidence lanes (Phase-6; extracted session 9 so
 * every ExplainPlan*Test lane asserts through ONE implementation).
 *
 * MySQL: every EXPLAIN row's access type must not be 'ALL' (a full table
 * scan). SQLite: every EXPLAIN QUERY PLAN detail must use an index — a
 * SCAN that does not name an index (no 'USING') fails. TEMP B-TREE rows
 * (GROUP BY / ORDER BY materializations) carry no 'SCAN' and pass.
 *
 * Companion lanes: ExplainPlanTest (catalog hot set), AnalyticsReadsExplain
 * PlanTest (dashboard/funnel aggregates + the retention prune), OrderList
 * ExplainPlanTest (the buyer order-list hot reads).
 */
final class ExplainPlanAssertions
{
    /**
     * Assert that the EXPLAIN plan of $sql uses indexes on the active
     * driver (local SQLite / CI MySQL 8.4).
     *
     * $sql carries LITERAL values (binds would need prepared EXPLAIN
     * statements); call sites mirror their production statement shapes
     * exactly otherwise.
     */
    public static function assertPlansUseIndexes(string $label, string $sql): void
    {
        $driver = db()->DBDriver;

        if ($driver === 'MySQLi') {
            $rows = db()->query('EXPLAIN ' . $sql)->getResultArray();

            foreach ($rows as $row) {
                Assert::assertNotSame(
                    'ALL',
                    (string) ($row['type'] ?? ''),
                    sprintf(
                        '%s: MySQL full table scan on table "%s" — index missing.',
                        $label,
                        (string) ($row['table'] ?? '?'),
                    ),
                );
            }

            return;
        }

        if ($driver === 'SQLite3') {
            $rows = db()->query('EXPLAIN QUERY PLAN ' . $sql)->getResultArray();

            Assert::assertNotSame([], $rows, sprintf('%s: no plan rows returned.', $label));

            foreach ($rows as $row) {
                $detail = (string) ($row['detail'] ?? '');

                $isScanWithoutIndex = str_contains($detail, 'SCAN')
                    && ! str_contains($detail, 'USING');

                Assert::assertFalse(
                    $isScanWithoutIndex,
                    sprintf('%s: SQLite full table scan ("%s") — index missing.', $label, $detail),
                );
            }

            return;
        }

        throw new RuntimeException(sprintf('Unsupported driver %s for the EXPLAIN lane.', $driver));
    }
}
