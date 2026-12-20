<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Analytics;

use DateTimeImmutable;
use Modules\Analytics\Application\Queries\AnalyticsDashboardQuery;
use Modules\Analytics\Domain\Contracts\AnalyticsAggregateReadInterface;
use Tests\Support\Analytics\InMemoryAnalyticsEventRepository;
use Tests\Support\TestCase;

/**
 * ERN-5 unit gate (external audit P1-2): the dashboard read model's
 * topActors limit is VALIDATED — clamped into [1, MAX_TOP_ACTOR_LIMIT] —
 * before it reaches the aggregate read repository, and the Application
 * query maps repository rows without issuing SQL of its own (the
 * aggregate read is a recording double, not a database).
 *
 * @covers ANA-004
 */
final class AnalyticsDashboardLimitTest extends TestCase
{
    public function testTopActorsLimitIsClampedIntoTheValidatedRange(): void
    {
        $aggregates = new RecordingAggregateRead();

        $query = new AnalyticsDashboardQuery(
            new InMemoryAnalyticsEventRepository(),
            $aggregates,
        );

        $query->topActors('payment.succeeded', 10);
        self::assertSame([10], $aggregates->topActorLimits, 'An in-range limit passes through unchanged.');

        $aggregates->topActorLimits = [];

        $query->topActors('payment.succeeded', 0);
        self::assertSame(
            [1],
            $aggregates->topActorLimits,
            'A limit below 1 is floored to 1 (never an empty LIMIT).',
        );

        $aggregates->topActorLimits = [];

        $query->topActors('payment.succeeded', -5);
        self::assertSame([1], $aggregates->topActorLimits, 'Negative limits floor to 1 too.');

        $aggregates->topActorLimits = [];

        $query->topActors('payment.succeeded', 10_000_000);
        self::assertSame(
            [AnalyticsDashboardQuery::MAX_TOP_ACTOR_LIMIT],
            $aggregates->topActorLimits,
            'A caller-supplied unbounded limit is capped at MAX_TOP_ACTOR_LIMIT — the pre-fix code had no maximum.',
        );
    }

    public function testAggregateRowsAreMappedWithoutApplicationSql(): void
    {
        $aggregates = new RecordingAggregateRead();
        $aggregates->dailyRows = [
            ['day' => '2026-12-16', 'total' => 1],
            ['day' => '2026-12-17', 'total' => 2],
        ];
        $aggregates->topActorRows = [
            ['actor_id' => 9, 'total' => 2],
            ['actor_id' => 4, 'total' => 1],
        ];

        $query = new AnalyticsDashboardQuery(
            new InMemoryAnalyticsEventRepository(),
            $aggregates,
        );

        $since = new DateTimeImmutable('2026-12-01 00:00:00');

        self::assertSame(
            ['2026-12-16' => 1, '2026-12-17' => 2],
            $query->dailySeries('payment.succeeded', $since),
        );
        self::assertSame(
            [9 => 2, 4 => 1],
            $query->topActors('payment.succeeded', 10),
        );
        self::assertSame(['payment.succeeded'], $aggregates->dailySeriesNames);
    }
}

/**
 * Recording double for the aggregate read contract: returns scripted rows
 * and captures the arguments the Application query passes — proving the
 * validated bounds and the mapping behavior WITHOUT any database.
 */
final class RecordingAggregateRead implements AnalyticsAggregateReadInterface
{
    /** @var list<int> every $limit the Application query forwarded */
    public array $topActorLimits = [];

    /** @var list<string> every $name dailySeries was called with */
    public array $dailySeriesNames = [];

    /** @var list<array{day: string, total: int}> */
    public array $dailyRows = [];

    /** @var list<array{actor_id: int, total: int}> */
    public array $topActorRows = [];

    public function dailySeries(string $name, DateTimeImmutable $since): array
    {
        $this->dailySeriesNames[] = $name;

        return $this->dailyRows;
    }

    public function topActors(string $name, int $limit): array
    {
        $this->topActorLimits[] = $limit;

        return $this->topActorRows;
    }
}
