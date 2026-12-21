<?php

declare(strict_types=1);

namespace Modules\Analytics\Infrastructure;

use DateTimeImmutable;
use Modules\Analytics\Domain\Contracts\AnalyticsEventRepositoryInterface;
use Modules\Analytics\Domain\Entities\AnalyticsEvent;

/**
 * MySQL/SQLite implementation of the analytics sink (ANA-003).
 *
 * Bound-parameter SQL with explicit projections (no SELECT *). The
 * batched delete uses a derived-table id subquery so the statement is
 * portable across MySQL 8 (dodges the target-table subquery restriction)
 * and the SQLite test lane (which lacks DELETE ... LIMIT support).
 * Rows are append-only: no UPDATE path exists, retention deletes whole
 * rows only.
 *
 * Session-9 EXPLAIN-lane finding: the prune's inner batch orders by
 * occurred_at (NOT id) so the occurred_at index serves BOTH the range
 * filter and the ordering on both drivers — ORDER BY id forced SQLite
 * into a bare rowid table scan despite the index (an append-only table
 * makes the two orderings equivalent anyway; proven by
 * AnalyticsReadsExplainPlanTest).
 *
 * @covers ANA-003
 */
final class DatabaseAnalyticsEventRepository implements AnalyticsEventRepositoryInterface
{
    private const TABLE = 'analytics_events';

    public function insert(AnalyticsEvent $event): int
    {
        db()->table(self::TABLE)->insert($event->toArray());

        return (int) db()->insertID();
    }

    public function countByName(string $name, DateTimeImmutable $since): int
    {
        $row = db()->query(
            'SELECT COUNT(*) AS total FROM ' . db()->prefixTable(self::TABLE)
            . ' WHERE event_name = ? AND occurred_at >= ?',
            [$name, $since->format('Y-m-d H:i:s')],
        )->getRowArray();

        return (int) ($row['total'] ?? 0);
    }

    public function countByNames(array $names, DateTimeImmutable $since): int
    {
        if ($names === []) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($names), '?'));

        $row = db()->query(
            'SELECT COUNT(*) AS total FROM ' . db()->prefixTable(self::TABLE)
            . ' WHERE event_name IN (' . $placeholders . ') AND occurred_at >= ?',
            [...$names, $since->format('Y-m-d H:i:s')],
        )->getRowArray();

        return (int) ($row['total'] ?? 0);
    }

    public function countsGroupedByName(DateTimeImmutable $since): array
    {
        return db()->query(
            'SELECT event_name, COUNT(*) AS total FROM ' . db()->prefixTable(self::TABLE)
            . ' WHERE occurred_at >= ?'
            . ' GROUP BY event_name'
            . ' ORDER BY event_name ASC',
            [$since->format('Y-m-d H:i:s')],
        )->getResultArray();
    }

    public function deleteOlderThan(DateTimeImmutable $before, int $limit): int
    {
        $limit = max(1, $limit);

        db()->query(
            'DELETE FROM ' . db()->prefixTable(self::TABLE)
            . ' WHERE id IN ('
            . 'SELECT batch_id FROM ('
            . 'SELECT id AS batch_id FROM ' . db()->prefixTable(self::TABLE)
            . ' WHERE occurred_at < ?'
            . ' ORDER BY occurred_at ASC LIMIT ' . $limit
            . ') AS prune_batch'
            . ')',
            [$before->format('Y-m-d H:i:s')],
        );

        return (int) db()->affectedRows();
    }
}
