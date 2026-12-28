<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use DateTimeImmutable;
use DateTimeZone;
use Modules\Analytics\Infrastructure\DatabaseAnalyticsAggregateRead;
use Modules\Analytics\Infrastructure\DatabaseAnalyticsFunnelRead;
use Modules\Analytics\Infrastructure\DatabaseProvider;
use Modules\Analytics\Domain\Entities\AnalyticsEvent;
use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * PM4-REM-01 (PM-AUD-04 finding PM4-COV-01 d, 2026-12-28): none of the
 * Analytics aggregate / funnel / prune SQL had ever run on MySQL inside the
 * suite — every statement lived on the SQLite lane (the platform-divergent
 * DATE() grouping, the string-typed COUNT, the derived-table prune). The
 * PM-AUD-04 probe executed them on the local 8.4.10 and found them sound;
 * this lane keeps that evidence in the suite. Real-engine instrument, not a
 * race: ENV-GATED like the whole lane.
 *
 * @covers PM4-COV-01
 */
final class AnalyticsReadsMySqlTest extends MysqlConcurrencyTestCase
{
    private const VIEWED = 'probe.pm4_viewed';
    private const OLD    = 'probe.pm4_old';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    public function testTheDashboardAggregatesExecuteOnMysql(): void
    {
        $at  = new DateTimeImmutable('2026-12-28 12:00:00', new DateTimeZone('UTC'));
        $now = $at->modify('+1 hour');

        $this->insert(self::VIEWED, 7, $at, $now);
        $this->insert(self::VIEWED, 7, $at->modify('-1 day'), $now);
        $this->insert(self::VIEWED, 8, $at, $now);
        $this->insert(self::OLD, null, $at->modify('-400 days'), $now);

        $since     = $at->modify('-30 days');
        $aggregate = new DatabaseAnalyticsAggregateRead();
        $funnel    = new DatabaseAnalyticsFunnelRead();
        $events    = DatabaseProvider::analyticsEventRepository();

        self::assertSame(
            [['day' => '2026-12-27', 'total' => 1], ['day' => '2026-12-28', 'total' => 2]],
            $aggregate->dailySeries(self::VIEWED, $since),
            'DATE() buckets answer integers on MySQL too (COUNT arrives as a string there).',
        );
        self::assertSame(
            [['actor_id' => 7, 'total' => 2], ['actor_id' => 8, 'total' => 1]],
            $aggregate->topActors(self::VIEWED, 10),
        );
        self::assertSame(
            [['event_name' => self::VIEWED, 'total' => 3]],
            $funnel->totalsForNames([self::VIEWED, self::OLD], $since),
            'The window excludes the out-of-range name.',
        );
        self::assertSame(
            [['day' => '2026-12-27', 'event_name' => self::VIEWED, 'total' => 1], ['day' => '2026-12-28', 'event_name' => self::VIEWED, 'total' => 2]],
            $funnel->dailyTotalsForNames([self::VIEWED, self::OLD], $since),
        );
        self::assertSame(
            [['event_name' => self::OLD, 'total' => 1], ['event_name' => self::VIEWED, 'total' => 3]],
            $events->countsGroupedByName($at->modify('-500 days')),
            'Grouped counts stay ordered by name on MySQL.',
        );
    }

    public function testThePruneDeletesOnlyTheRowsPastTheWindowOnMysql(): void
    {
        $at  = new DateTimeImmutable('2026-12-28 12:00:00', new DateTimeZone('UTC'));
        $now = $at->modify('+1 hour');

        $this->insert(self::OLD, null, $at->modify('-400 days'), $now);
        $this->insert(self::VIEWED, 7, $at, $now);

        $events = DatabaseProvider::analyticsEventRepository();

        self::assertSame(1, $events->deleteOlderThan($at->modify('-365 days'), 1000), 'The derived-table prune answers the affected count on MySQL.');
        self::assertSame(1, $this->countRows('analytics_events', ['event_name' => self::VIEWED]));
        self::assertSame(0, $this->countRows('analytics_events', ['event_name' => self::OLD]));
        self::assertSame(0, $events->deleteOlderThan($at->modify('-365 days'), 1000), 'Idempotent: a second sweep deletes nothing.');
    }

    private function insert(string $name, ?int $actorId, DateTimeImmutable $occurredAt, DateTimeImmutable $createdAt): void
    {
        DatabaseProvider::analyticsEventRepository()->insert(new AnalyticsEvent(
            null,
            $name,
            'Probe',
            $occurredAt,
            $actorId,
            null,
            ['k' => 'v'],
            $createdAt,
        ));
    }
}
