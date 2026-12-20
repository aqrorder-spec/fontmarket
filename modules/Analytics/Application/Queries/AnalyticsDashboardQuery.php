<?php

declare(strict_types=1);

namespace Modules\Analytics\Application\Queries;

use DateTimeImmutable;
use Modules\Analytics\Application\Contracts\AnalyticsDashboardQueryInterface;
use Modules\Analytics\Domain\Contracts\AnalyticsAggregateReadInterface;
use Modules\Analytics\Domain\Contracts\AnalyticsEventRepositoryInterface;

/**
 * Admin analytics read model over analytics_events (ANA-004).
 *
 * Any-scope by design: the ANALYTICS_READ gate lives in Presentation
 * (PRD §6.12 — finance/admin dashboards). Explicit projections only; no
 * SELECT *.
 *
 * ERN-5 (external audit P1-2): this Application query class issues NO SQL
 * of its own — eventCounts goes through the write-side repository contract
 * (countsGroupedByName) and the day-bucketed/top-actor aggregates through
 * the Infrastructure read repository contract
 * (AnalyticsAggregateReadInterface). The class only orchestrates: row
 * reshaping and validated bounds.
 *
 * @covers ANA-004
 */
final class AnalyticsDashboardQuery implements AnalyticsDashboardQueryInterface
{
    /**
     * Validated upper bound for the top-actor listing (external audit P1-2:
     * the limit previously had no maximum — a caller-supplied 10_000_000
     * would have produced an unbounded LIMIT).
     */
    public const MAX_TOP_ACTOR_LIMIT = 100;

    public function __construct(
        private readonly AnalyticsEventRepositoryInterface $repository,
        private readonly AnalyticsAggregateReadInterface $aggregates,
    ) {
    }

    public function eventCounts(DateTimeImmutable $since): array
    {
        $counts = [];

        foreach ($this->repository->countsGroupedByName($since) as $row) {
            $counts[(string) $row['event_name']] = (int) $row['total'];
        }

        return $counts;
    }

    public function dailySeries(string $name, DateTimeImmutable $since): array
    {
        $series = [];

        foreach ($this->aggregates->dailySeries($name, $since) as $row) {
            $series[(string) $row['day']] = (int) $row['total'];
        }

        return $series;
    }

    public function topActors(string $name, int $limit = 10): array
    {
        $limit = min(self::MAX_TOP_ACTOR_LIMIT, max(1, $limit));

        $actors = [];

        foreach ($this->aggregates->topActors($name, $limit) as $row) {
            $actors[(int) $row['actor_id']] = (int) $row['total'];
        }

        return $actors;
    }
}
