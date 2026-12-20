<?php

declare(strict_types=1);

namespace Modules\Analytics\Infrastructure;

use DateTimeImmutable;
use Modules\Analytics\Domain\Contracts\AnalyticsAggregateReadInterface;

/**
 * MySQL/SQLite implementation of the analytics dashboard aggregate reads
 * (ANA-004; ERN-5: SQL lives in Infrastructure, the Application read model
 * orchestrates only).
 *
 * Bound-parameter SQL with explicit projections (no SELECT *). The two
 * statements are portable across MySQL 8 and the SQLite test lane: DATE()
 * grouping is supported by both drivers.
 *
 * @covers ANA-004
 */
final class DatabaseAnalyticsAggregateRead implements AnalyticsAggregateReadInterface
{
    private const TABLE = 'analytics_events';

    /**
     * @return list<array{day: string, total: int}>
     */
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

        return array_map(
            static fn (array $row): array => [
                'day'   => (string) $row['day'],
                'total' => (int) $row['total'],
            ],
            $rows,
        );
    }

    /**
     * @return list<array{actor_id: int, total: int}>
     */
    public function topActors(string $name, int $limit): array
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

        return array_map(
            static fn (array $row): array => [
                'actor_id' => (int) $row['actor_id'],
                'total'    => (int) $row['total'],
            ],
            $rows,
        );
    }
}
