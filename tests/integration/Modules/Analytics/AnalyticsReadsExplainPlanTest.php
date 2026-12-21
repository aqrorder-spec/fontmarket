<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Analytics;

use Modules\Analytics\Database\Migrations\CreateAnalyticsTables;
use Tests\Support\Explain\ExplainPlanAssertions;
use Tests\Support\TestCase;

/**
 * Phase-6 EXPLAIN evidence lane — session-9 completion: the analytics half
 * of the residual owner-run EXPLAIN field ("order list + dashboard
 * aggregates remain owner-run — EXPLAIN at the owner gate", CHECKPOINTS)
 * becomes SUITE-PRODUCED, mirroring the session-6 catalog lane.
 *
 * Statements covered (each mirrors its production shape exactly — the
 * repositories' bound parameters are inlined as literals, EXPLAIN only):
 *
 *   1. funnel totalsForNames (event_name IN + occurred_at >=);
 *   2. funnel dailyTotalsForNames (same window + DATE() grouping);
 *   3. dashboard eventCounts (countsGroupedByName — occurred_at window);
 *   4. dashboard dailySeries (event_name equality + occurred_at window);
 *   5. dashboard topActors (event_name equality, actor_id NOT NULL);
 *   6. retention prune batched delete (its inner occurred_at scan is the
 *      documented purpose of the standalone occurred_at index — the
 *      migration's whole index plan is now suite-proven).
 *
 * Seeding is deliberately SKEWED so every filtered predicate stays
 * selective (a matching minority): full-scan-leaning cardinalities would
 * let a cost planner legitimately prefer ALL.
 *
 * @covers ANA-004
 */
final class AnalyticsReadsExplainPlanTest extends TestCase
{
    private const SINCE = '2026-11-01 00:00:00';
    private const PRUNE_CUTOFF = '2025-06-01 00:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        if (! \Tests\Support\Table::exists('analytics_events')) {
            (new CreateAnalyticsTables())->up();
        }

        $this->seedEvents();
    }

    protected function tearDown(): void
    {
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testFunnelTotalsReadUsesIndexes(): void
    {
        $sql = 'SELECT event_name, COUNT(*) AS total'
            . ' FROM ' . db()->prefixTable('analytics_events')
            . " WHERE event_name IN ('lane.funnel-a', 'lane.funnel-b')"
            . " AND occurred_at >= '" . self::SINCE . "'"
            . ' GROUP BY event_name'
            . ' ORDER BY event_name ASC';

        ExplainPlanAssertions::assertPlansUseIndexes('funnel totalsForNames', $sql);
    }

    public function testFunnelDailyTotalsReadUsesIndexes(): void
    {
        $sql = 'SELECT DATE(occurred_at) AS day, event_name, COUNT(*) AS total'
            . ' FROM ' . db()->prefixTable('analytics_events')
            . " WHERE event_name IN ('lane.funnel-a', 'lane.funnel-b')"
            . " AND occurred_at >= '" . self::SINCE . "'"
            . ' GROUP BY DATE(occurred_at), event_name'
            . ' ORDER BY day ASC, event_name ASC';

        ExplainPlanAssertions::assertPlansUseIndexes('funnel dailyTotalsForNames', $sql);
    }

    public function testDashboardEventCountsReadUsesIndexes(): void
    {
        $sql = 'SELECT event_name, COUNT(*) AS total'
            . ' FROM ' . db()->prefixTable('analytics_events')
            . " WHERE occurred_at >= '" . self::SINCE . "'"
            . ' GROUP BY event_name'
            . ' ORDER BY event_name ASC';

        ExplainPlanAssertions::assertPlansUseIndexes('dashboard eventCounts (countsGroupedByName)', $sql);
    }

    public function testDashboardDailySeriesReadUsesIndexes(): void
    {
        $sql = 'SELECT DATE(occurred_at) AS day, COUNT(*) AS total'
            . ' FROM ' . db()->prefixTable('analytics_events')
            . " WHERE event_name = 'lane.funnel-a' AND occurred_at >= '" . self::SINCE . "'"
            . ' GROUP BY DATE(occurred_at)'
            . ' ORDER BY day ASC';

        ExplainPlanAssertions::assertPlansUseIndexes('dashboard dailySeries', $sql);
    }

    public function testDashboardTopActorsReadUsesIndexes(): void
    {
        $sql = 'SELECT actor_id, COUNT(*) AS total'
            . ' FROM ' . db()->prefixTable('analytics_events')
            . " WHERE event_name = 'lane.funnel-a' AND actor_id IS NOT NULL"
            . ' GROUP BY actor_id'
            . ' ORDER BY total DESC, actor_id ASC'
            . ' LIMIT 10';

        ExplainPlanAssertions::assertPlansUseIndexes('dashboard topActors', $sql);
    }

    /**
     * The prune's inner scan (occurred_at < cutoff, batch-ordered by the
     * same column) is the documented purpose of the standalone occurred_at
     * index — proving it closes the migration's whole index plan at the
     * suite tier. Session-9 finding: ORDER BY id ASC forced SQLite into a
     * bare rowid scan; the occurred_at ordering makes the index serve the
     * range filter AND the order on both drivers.
     */
    public function testRetentionPruneDeleteUsesIndexes(): void
    {
        $table = db()->prefixTable('analytics_events');

        $sql = 'DELETE FROM ' . $table
            . ' WHERE id IN ('
            . 'SELECT batch_id FROM ('
            . 'SELECT id AS batch_id FROM ' . $table
            . " WHERE occurred_at < '" . self::PRUNE_CUTOFF . "'"
            . ' ORDER BY occurred_at ASC LIMIT 500'
            . ') AS prune_batch'
            . ')';

        ExplainPlanAssertions::assertPlansUseIndexes('retention prune deleteOlderThan', $sql);
    }

    /**
     * Skewed staging: 6 rows inside the dashboard/funnel window, 24 outside
     * the window but not yet prunable, 6 past the prune cutoff — every
     * filtered predicate matches a MINORITY (6/36, 5/36, 3/36) so both
     * planners keep index access attractive.
     */
    private function seedEvents(): void
    {
        // Inside the window (>= SINCE): funnel names carry actors for the
        // topActors lane; one noise row keeps the IN-list selective.
        $this->row('lane.funnel-a', '2026-12-01 10:00:00', 7);
        $this->row('lane.funnel-a', '2026-12-01 11:00:00', 7);
        $this->row('lane.funnel-a', '2026-12-02 12:00:00', null);
        $this->row('lane.funnel-b', '2026-12-01 10:00:00', 8);
        $this->row('lane.funnel-b', '2026-12-02 12:00:00', 8);
        $this->row('lane.noise', '2026-12-02 13:00:00', null);

        // Between cutoff and window start: outside the dashboard window,
        // not yet prunable.
        for ($i = 0; $i < 24; $i++) {
            $this->row('lane.noise', sprintf('2026-05-%02d %02d:00:00', ($i % 28) + 1, $i % 24), null);
        }

        // Past the prune cutoff: the prune batch.
        for ($i = 0; $i < 6; $i++) {
            $this->row('lane.prune', sprintf('2025-01-%02d %02d:00:00', $i + 1, $i), null);
        }
    }

    private function row(string $name, string $occurredAt, ?int $actor): void
    {
        db()->table('analytics_events')->insert([
            'event_name'  => $name,
            'occurred_at' => $occurredAt,
            'actor_id'    => $actor,
            'payload'     => '{"lane":true}',
            'created_at'  => '2026-12-21 00:00:00',
        ]);
    }
}
