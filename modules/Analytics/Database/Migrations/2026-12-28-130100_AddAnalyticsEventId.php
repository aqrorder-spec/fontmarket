<?php

declare(strict_types=1);

namespace Modules\Analytics\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * PM4-ANA-01 (PM-AUD-04, 2026-12-28): the idempotency anchor on the
 * analytics sink.
 *
 * The outbox delivers at least once (OutboxProcessor dispatches then marks
 * processed in two steps; a later subscriber's failure retries the row), and
 * the wildcard recorder appended one fact per delivery — one event, N rows
 * (proven on MySQL 8.4.10 at the audit). analytics_events now carries the
 * replayed fact's identity:
 *
 *   event_id VARCHAR(40) NULL — the outbox row's UNIQUE event id ('OE-' +
 *     OpaqueId, 25 chars; the width mirrors outbox_events.event_id). NULL
 *     for the direct-recorded names (read-path events with no domain fact):
 *     multiple NULLs are distinct rows on MySQL, MariaDB and SQLite alike.
 *   UNIQUE(event_id) — the anchor the repository's no-op arm leans on.
 *
 * Additive and reversible. Existing rows keep NULL (append-only table, no
 * backfill: a fact recorded before the anchor cannot regain its identity).
 * Idempotent on every engine — the column and the index are each guarded by
 * introspection, never by a tracked history row (the SQLite test lane calls
 * up() directly).
 *
 * @covers ANA-003
 */
final class AddAnalyticsEventId extends Migration
{
    private const TABLE  = 'analytics_events';
    private const COLUMN = 'event_id';
    private const INDEX  = 'uk_analytics_events_event_id';

    public function up(): void
    {
        // CI4 caches a table's field list per process (dataCache); a list read
        // before this migration ran would answer stale. Introspect live.
        $this->db->resetDataCache();

        if (! $this->db->fieldExists(self::COLUMN, self::TABLE)) {
            $this->forge->addColumn(self::TABLE, [
                self::COLUMN => [
                    'type'       => 'VARCHAR',
                    'constraint' => 40,
                    'null'       => true,
                ],
            ]);
        }

        if ($this->uniqueIndexNames() === []) {
            $this->forge->addUniqueKey(self::COLUMN, self::INDEX);
            $this->forge->processIndexes(self::TABLE);
        }
    }

    public function down(): void
    {
        $this->db->resetDataCache();

        foreach ($this->uniqueIndexNames() as $indexName) {
            if ($this->db->DBDriver === 'MySQLi') {
                $this->db->query(
                    'ALTER TABLE ' . $this->db->escapeIdentifiers($this->db->DBPrefix . self::TABLE)
                    . ' DROP INDEX ' . $this->db->escapeIdentifiers($indexName),
                );

                continue;
            }

            $this->db->query('DROP INDEX IF EXISTS ' . $this->db->escapeIdentifiers($indexName));
        }

        if ($this->db->fieldExists(self::COLUMN, self::TABLE)) {
            $this->forge->dropColumn(self::TABLE, self::COLUMN);
        }
    }

    /**
     * Every UNIQUE index whose column list is exactly [event_id] — by
     * introspection, so the guard never depends on how an engine or the
     * table prefix named the index.
     *
     * @return list<string>
     */
    private function uniqueIndexNames(): array
    {
        $names = [];

        if ($this->db->DBDriver === 'MySQLi') {
            $rows = $this->db->query(
                'SHOW INDEX FROM ' . $this->db->escapeIdentifiers($this->db->DBPrefix . self::TABLE)
                . ' WHERE Column_name = ? AND Non_unique = 0',
                [self::COLUMN],
            )->getResultArray();

            foreach ($rows as $row) {
                $names[] = (string) $row['Key_name'];
            }

            return array_values(array_unique($names));
        }

        $table = $this->db->protectIdentifiers($this->db->DBPrefix . self::TABLE);

        foreach ($this->db->query('PRAGMA index_list(' . $table . ')')->getResultArray() as $index) {
            if ((int) ($index['unique'] ?? 0) !== 1) {
                continue;
            }

            $columns = array_column(
                $this->db->query('PRAGMA index_info(' . $this->db->protectIdentifiers((string) $index['name']) . ')')->getResultArray(),
                'name',
            );

            if ($columns === [self::COLUMN]) {
                $names[] = (string) $index['name'];
            }
        }

        return $names;
    }
}
