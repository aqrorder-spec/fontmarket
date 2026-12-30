<?php

declare(strict_types=1);

namespace Modules\Analytics\Infrastructure;

use CodeIgniter\Database\Exceptions\DatabaseException;
use Common\Persistence\UniqueKeyViolation;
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
        // PM-RIDER-01 (PM-AUD-04 PM4-ANA-03, 2026-12-30): a json_encode
        // failure on the fact's payload no longer DROPS SILENTLY to '{}'
        // — the drop stays (the analytics sink must never break a business
        // flow), but it is logged so the lost context is observable.
        try {
            $row = $event->toArray();

            if ($event->payload !== [] && ($row['payload'] ?? null) === '{}') {
                // A non-empty payload that encoded to the literal '{}' is
                // the entity's documented json_encode-failure fallback.
                log_message(
                    'warning',
                    '[analytics] fact {name}: payload context dropped — json_encode failed (invalid UTF-8?); the row stores the empty object',
                    ['name' => $event->eventName],
                );
            }

            db()->table(self::TABLE)->insert($row);
        } catch (DatabaseException $failure) {
            // PM4-ANA-01 (PM-AUD-04): the THROWN shape. The outbox delivers at
            // least once, so a redelivered fact arrives with an event_id the
            // anchor already holds. Classify the constraint death on THIS
            // table, VERIFY by the anchor re-read, answer the existing fact —
            // every other shape (and every unverified signal) rethrows
            // unchanged (fail-closed — the PM2-LIC-03 arms).
            if ($event->eventId === null || ! UniqueKeyViolation::onTable($failure, self::TABLE)) {
                throw $failure;
            }

            $existing = $this->findByEventId($event->eventId) ?? throw $failure;

            return (int) $existing->id;
        }

        $id = (int) db()->insertID();

        if ($id <= 0 && $event->eventId !== null) {
            // The default production posture: the insert failed SILENTLY
            // (insertID 0). The anchor re-read is the only discriminator — a
            // redelivered fact answers the existing id, anything else fails
            // loudly (never a phantom id 0).
            $existing = $this->findByEventId($event->eventId)
                ?? throw new \RuntimeException('analytics_events insert failed; no typed anchor matched.');

            return (int) $existing->id;
        }

        return $id;
    }

    public function findByEventId(string $eventId): ?AnalyticsEvent
    {
        $row = db()->table(self::TABLE)
            ->select('id, event_name, source_module, occurred_at, actor_id, correlation_id, payload, created_at, event_id')
            ->where('event_id', $eventId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : AnalyticsEvent::fromRow($row);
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
        $rows = db()->query(
            'SELECT event_name, COUNT(*) AS total FROM ' . db()->prefixTable(self::TABLE)
            . ' WHERE occurred_at >= ?'
            . ' GROUP BY event_name'
            . ' ORDER BY event_name ASC',
            [$since->format('Y-m-d H:i:s')],
        )->getResultArray();

        // MySQL answers COUNT(*) as a string — the contract says int (the
        // sibling reads already cast; found by the PM4-REM-01 real-engine lane).
        return array_map(
            static fn (array $row): array => [
                'event_name' => (string) $row['event_name'],
                'total'      => (int) $row['total'],
            ],
            $rows,
        );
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
