<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Analytics;

use CodeIgniter\Test\DatabaseTestTrait;
use DateTimeImmutable;
use Modules\Analytics\Application\Queries\AnalyticsDashboardQuery;
use Modules\Analytics\Database\Migrations\CreateAnalyticsTables;
use Modules\Analytics\Domain\Contracts\AnalyticsEventRepositoryInterface;
use Modules\Analytics\Domain\Entities\AnalyticsEvent;
use Modules\Analytics\Infrastructure\DatabaseProvider;
use Tests\Support\TestCase;

/**
 * SQLite integration lane for the analytics sink (ANA-003/ANA-004):
 * the 1300 migration table shape, count/grouped/daily/top-actor queries,
 * and the portable batched delete. Follows the Catalog/License staging
 * pattern: the migration runs explicitly (module migration discovery is
 * an aggregator concern), tables regress per test.
 *
 * @covers ANA-003 ANA-004
 */
final class AnalyticsRepositoryTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var bool
     */
    protected $migrate = false;

    /**
     * @var bool
     */
    protected $refresh = false;

    /**
     * @var string|null
     */
    protected $namespace = null;

    private ?CreateAnalyticsTables $migration = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migration = new CreateAnalyticsTables();

        // Guarded: the once-migration may already have created these tables.
        if (! \Tests\Support\Table::exists('analytics_events')) {
            $this->migration->up();
        }
    }

    protected function tearDown(): void
    {
        // Rows only (Tests\Support\Table::truncateMaster()) — dropping the
        // tables here stranded every later lane (missing-table cascades).
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testMigrationShapesAnalyticsEventsTable(): void
    {
        $fields = db()->getFieldNames(db()->prefixTable('analytics_events'));

        self::assertSame(
            [
                'id',
                'event_name',
                'source_module',
                'occurred_at',
                'actor_id',
                'correlation_id',
                'payload',
                'created_at',
                'event_id', // PM4-ANA-01: the redelivery anchor, appended by AddAnalyticsEventId.
            ],
            $fields,
            'No updated_at: rows are append-only.',
        );
    }

    public function testInsertAssignsIdsAndCountByNameHonorsTheSinceBoundary(): void
    {
        $repository = DatabaseProvider::analyticsEventRepository();

        $id = $this->insertEvent($repository, 'payment.succeeded', '2026-11-20 10:00:00', 9);
        $this->insertEvent($repository, 'payment.succeeded', '2026-12-05 10:00:00', 9);
        $this->insertEvent($repository, 'payment.succeeded', '2025-12-01 10:00:00', 8); // before the window
        $this->insertEvent($repository, 'payment.failed', '2026-12-06 10:00:00', null);

        self::assertGreaterThan(0, $id);
        // since = 2026-11-01: the 2025-12-01 row is BEFORE the window and
        // excluded (the boundary is honored) — the two in-window rows count.
        self::assertSame(2, $repository->countByName('payment.succeeded', new DateTimeImmutable('2026-11-01 00:00:00')));
        self::assertSame(1, $repository->countByName('payment.failed', new DateTimeImmutable('2026-11-01 00:00:00')));
        self::assertSame(0, $repository->countByName('order.fulfilled', new DateTimeImmutable('2026-11-01 00:00:00')));
    }

    public function testCountByNamesTotalsAcrossNames(): void
    {
        $repository = DatabaseProvider::analyticsEventRepository();

        $this->insertEvent($repository, 'payment.succeeded', '2026-12-01 10:00:00', 9);
        $this->insertEvent($repository, 'payment.succeeded', '2026-12-02 10:00:00', 9);
        $this->insertEvent($repository, 'payment.failed', '2026-12-03 10:00:00', null);
        $this->insertEvent($repository, 'order.fulfilled', '2026-12-04 10:00:00', 9);

        $since = new DateTimeImmutable('2026-11-01 00:00:00');

        self::assertSame(3, $repository->countByNames(['payment.succeeded', 'payment.failed'], $since));
        self::assertSame(4, $repository->countByNames(['payment.succeeded', 'payment.failed', 'order.fulfilled'], $since));
        self::assertSame(0, $repository->countByNames([], $since));
    }

    public function testCountsGroupedByNameReturnsOrderedRows(): void
    {
        $repository = DatabaseProvider::analyticsEventRepository();

        $this->insertEvent($repository, 'payment.succeeded', '2026-12-01 10:00:00', 9);
        $this->insertEvent($repository, 'payment.succeeded', '2026-12-02 10:00:00', 9);
        $this->insertEvent($repository, 'payment.failed', '2026-12-03 10:00:00', null);
        $this->insertEvent($repository, 'payment.failed', '2025-12-03 10:00:00', null); // before the window

        $rows = $repository->countsGroupedByName(new DateTimeImmutable('2026-11-01 00:00:00'));

        self::assertCount(2, $rows);
        self::assertSame('payment.failed', $rows[0]['event_name']);
        self::assertEquals(1, (int) $rows[0]['total']);
        self::assertSame('payment.succeeded', $rows[1]['event_name']);
        self::assertEquals(2, (int) $rows[1]['total']);
    }

    public function testDeleteOlderThanIsBatchedAndPortable(): void
    {
        $repository = DatabaseProvider::analyticsEventRepository();

        foreach (['2025-01-01', '2025-01-02', '2025-01-03'] as $day) {
            $this->insertEvent($repository, 'payment.succeeded', $day . ' 10:00:00', 9);
        }

        $this->insertEvent($repository, 'payment.succeeded', '2026-12-01 10:00:00', 9); // kept

        $cutoff = new DateTimeImmutable('2026-01-01 00:00:00');

        self::assertSame(2, $repository->deleteOlderThan($cutoff, 2), 'First batch deletes two old rows.');
        self::assertSame(1, $repository->deleteOlderThan($cutoff, 2), 'Second batch deletes the remainder.');
        self::assertSame(0, $repository->deleteOlderThan($cutoff, 2), 'Idempotent: nothing older remains.');
        self::assertSame(1, $repository->countByName('payment.succeeded', new DateTimeImmutable('2000-01-01 00:00:00')));
    }

    public function testDashboardQueryAggregatesDailySeriesTopActorsAndCounts(): void
    {
        $repository = DatabaseProvider::analyticsEventRepository();

        $this->insertEvent($repository, 'payment.succeeded', '2026-12-16 10:00:00', 9);
        $this->insertEvent($repository, 'payment.succeeded', '2026-12-17 10:00:00', 9);
        $this->insertEvent($repository, 'payment.succeeded', '2026-12-17 11:00:00', 4);
        $this->insertEvent($repository, 'payment.failed', '2026-12-17 12:00:00', 4);

        $query = new AnalyticsDashboardQuery(
            $repository,
            DatabaseProvider::analyticsAggregateRead(),
        );
        $since = new DateTimeImmutable('2026-12-01 00:00:00');

        self::assertSame(
            ['2026-12-16' => 1, '2026-12-17' => 2],
            $query->dailySeries('payment.succeeded', $since),
        );

        self::assertSame(
            [9 => 2, 4 => 1],
            $query->topActors('payment.succeeded', 10),
            'Actor ids only, ordered by total DESC then actor_id ASC.',
        );

        self::assertSame(
            ['payment.failed' => 1, 'payment.succeeded' => 3],
            $query->eventCounts($since),
        );
    }

    /**
     * PM-RIDER-01 (PM-AUD-04 PM4-ANA-03, 2026-12-30): a payload whose
     * json_encode FAILS (invalid UTF-8) still lands as a row — the
     * analytics sink must never break a business flow — but the dropped
     * context is now LOGGED (before the fix it vanished silently as '{}' —
     * the audit's exact words: "the fact's context is dropped without a
     * log line").
     */
    public function testAnUndecodablePayloadLandsWithTheEmptyObjectAndIsLogged(): void
    {
        $repository = DatabaseProvider::analyticsEventRepository();

        $id = $repository->insert(new AnalyticsEvent(
            null,
            'catalog.product_viewed',
            'Test',
            new DateTimeImmutable('2026-12-18 10:00:00'),
            42,
            'req_ana03',
            ['order_id' => 1, 'tainted' => "\xC3\x28"], // invalid UTF-8 byte sequence
            new DateTimeImmutable('2026-12-18 10:00:00'),
        ));

        self::assertNotSame(0, $id, 'The row lands — the sink never breaks a business flow.');

        $row = db()->table('analytics_events')->select('payload')->where('id', $id)->get()->getRowArray();

        self::assertSame('{}', $row['payload'], 'The undecodable context is stored as the empty object (the entity fallback).');
        self::assertLogContains('warning', '[analytics] fact catalog.product_viewed: payload context dropped', 'PM4-ANA-03: the drop is observable, never silent.');
    }

    private function insertEvent(AnalyticsEventRepositoryInterface $repository, string $name, string $occurredAt, ?int $actorId): int
    {
        $at = new DateTimeImmutable($occurredAt);

        return $repository->insert(new AnalyticsEvent(
            null,
            $name,
            'Test',
            $at,
            $actorId,
            'req_it',
            ['order_id' => 1],
            $at,
        ));
    }
}
