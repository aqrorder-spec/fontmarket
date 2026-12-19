<?php

declare(strict_types=1);

namespace Modules\Analytics\Application\Queries;

use DateTimeImmutable;
use Modules\Analytics\Application\Contracts\AnalyticsDashboardQueryInterface;
use Modules\Analytics\Domain\Contracts\AnalyticsEventRepositoryInterface;

/**
 * Admin analytics read model over analytics_events (ANA-004).
 *
 * Any-scope by design: the ANALYTICS_READ gate lives in Presentation
 * (PRD §6.12 — finance/admin dashboards). Explicit projections only; no
 * SELECT *. eventCounts goes through the repository contract
 * (countsGroupedByName); the day-bucketed and top-actor aggregates are
 * bound-parameter SQL over the same append-only table (the write-side
 * repository contract intentionally stays minimal).
 *
 * @covers ANA-004
 */
final class AnalyticsDashboardQuery implements AnalyticsDashboardQueryInterface
{
    private const TABLE = 'analytics_events';

    public function __construct(private readonly AnalyticsEventRepositoryInterface $repository)
    {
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
        $rows = db()->query(
            'SELECT DATE(occurred_at) AS day, COUNT(*) AS total'
            . ' FROM ' . db()->prefixTable(self::TABLE)
            . ' WHERE event_name = ? AND occurred_at >= ?'
            . ' GROUP BY DATE(occurred_at)'
            . ' ORDER BY day ASC',
            [$name, $since->format('Y-m-d H:i:s')],
        )->getResultArray();

        $series = [];

        foreach ($rows as $row) {
            $series[(string) $row['day']] = (int) $row['total'];
        }

        return $series;
    }

    public function topActors(string $name, int $limit = 10): array
    {
        $limit = max(1, $limit);

        $rows = db()->query(
            'SELECT actor_id, COUNT(*) AS total'
            . ' FROM ' . db()->prefixTable(self::TABLE)
            . ' WHERE event_name = ? AND actor_id IS NOT NULL'
            . ' GROUP BY actor_id'
            . ' ORDER BY total DESC, actor_id ASC'
            . ' LIMIT ' . $limit,
            [$name],
        )->getResultArray();

        $actors = [];

        foreach ($rows as $row) {
            $actors[(int) $row['actor_id']] = (int) $row['total'];
        }

        return $actors;
    }
}
