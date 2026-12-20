<?php

declare(strict_types=1);

namespace Modules\Analytics\Infrastructure;

use DateTimeImmutable;
use Modules\Analytics\Domain\Contracts\AnalyticsFunnelReadInterface;

/**
 * MySQL/SQLite implementation of the funnel read (Phase-6 funnel/report;
 * ANA-004 family): one grouped statement per read over the (event_name,
 * occurred_at) index — bound parameters, explicit projections, dynamic
 * IN-lists as placeholders only. Driver-portable DATE() grouping follows
 * the dailySeries precedent.
 *
 * Empty name lists short-circuit to [] (never an IN () SQL error).
 *
 * @covers ANA-004
 */
final class DatabaseAnalyticsFunnelRead implements AnalyticsFunnelReadInterface
{
    private const TABLE = 'analytics_events';

    /**
     * @param list<string> $names
     *
     * @return list<array{event_name: string, total: int}>
     */
    public function totalsForNames(array $names, DateTimeImmutable $since): array
    {
        if ($names === []) {
            return [];
        }

        [$placeholders, $params] = self::inList($names);
        $params[] = $since->format('Y-m-d H:i:s');

        $rows = db()->query(
            'SELECT event_name, COUNT(*) AS total'
            . ' FROM ' . db()->prefixTable(self::TABLE)
            . ' WHERE event_name IN (' . $placeholders . ') AND occurred_at >= ?'
            . ' GROUP BY event_name'
            . ' ORDER BY event_name ASC',
            $params,
        )->getResultArray();

        return array_map(
            static fn (array $row): array => [
                'event_name' => (string) $row['event_name'],
                'total'       => (int) $row['total'],
            ],
            $rows,
        );
    }

    /**
     * @param list<string> $names
     *
     * @return list<array{day: string, event_name: string, total: int}>
     */
    public function dailyTotalsForNames(array $names, DateTimeImmutable $since): array
    {
        if ($names === []) {
            return [];
        }

        [$placeholders, $params] = self::inList($names);
        $params[] = $since->format('Y-m-d H:i:s');

        $rows = db()->query(
            'SELECT DATE(occurred_at) AS day, event_name, COUNT(*) AS total'
            . ' FROM ' . db()->prefixTable(self::TABLE)
            . ' WHERE event_name IN (' . $placeholders . ') AND occurred_at >= ?'
            . ' GROUP BY DATE(occurred_at), event_name'
            . ' ORDER BY day ASC, event_name ASC',
            $params,
        )->getResultArray();

        return array_map(
            static fn (array $row): array => [
                'day'        => (string) $row['day'],
                'event_name' => (string) $row['event_name'],
                'total'      => (int) $row['total'],
            ],
            $rows,
        );
    }

    /**
     * @param list<string> $names
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function inList(array $names): array
    {
        $placeholders = implode(', ', array_fill(0, count($names), '?'));

        return [$placeholders, array_values($names)];
    }
}
