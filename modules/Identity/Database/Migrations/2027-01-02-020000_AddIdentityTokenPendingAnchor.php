<?php

declare(strict_types=1);

namespace Modules\Identity\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * PM-RIDER-03 (PM-AUD-05 §2.4, 2027-01-02): the identity_tokens pending
 * anchor — the ledger sweep's ONE schema-carrying item (S1), the
 * CRE-01 recipe verbatim.
 *
 * The comment on the table's original key set promised "at most one
 * PENDING row per (user, purpose) is enforced by the issue path
 * (deletePending + insert)" — a promise with no anchor: two concurrent
 * requests both passed deletePending's free answer and inserted two
 * pending rows (the audit's §2.4 note, the PM5-CRE-01 class). The
 * at-most-one-pending rule moves INTO the database:
 *
 *   pending_token_key VARCHAR(64) NULL VIRTUAL generated column =
 *     CASE WHEN consumed_at IS NULL THEN CONCAT(user_id, ':', purpose) END
 *   UNIQUE uk_identity_tokens_pending_anchor (pending_token_key)
 *
 * NULL for consumed rows (multiple NULLs stay distinct rows on MySQL,
 * MariaDB and SQLite alike), so token HISTORY is preserved exactly as
 * before — the retention owner-note (§2.4's "identity_tokens is never
 * pruned", the NOT-04 family) is untouched. The issue commands
 * (RequestPasswordReset / RequestEmailVerification) classify the
 * anchor's collision on both CI4 shapes into the typed
 * IdentityTokenAlreadyPending (log + the surface's own generic
 * outcome — no enumeration change; the delete-invalidate-link behavior
 * stays the recorded owner note).
 *
 * CI4 4.7.7's Forge cannot express a generated column → raw SQL per
 * engine (the PM4-ANA-01 / CRE-01 recipe), idempotent by INTROSPECTION
 * — the column and the index are each guarded, never by a tracked
 * history row (the SQLite test lane runs migrations once per process
 * AND lanes re-run up() directly). down() drops the index first, then
 * the column.
 *
 * PK/FK audit (the standing mandate): no PK touched, no FK touched, no
 * table added (EXPECTED_TABLES stays 79); ONE generated non-key column +
 * ONE unique index. The schema contract (v7) carries both.
 *
 * @covers AUTH-002 PM5 §2.4
 */
final class AddIdentityTokenPendingAnchor extends Migration
{
    private const TABLE  = 'identity_tokens';
    private const COLUMN = 'pending_token_key';
    private const INDEX  = 'uk_identity_tokens_pending_anchor';

    /**
     * The pending-anchor body — the one "at most one pending row per
     * (user, purpose)" rule, in the database. Per engine: CONCAT is
     * absent on SQLite and '||' is OR on MySQL — the split is the whole
     * point (the CRE-01 raw-SQL-per-engine recipe).
     */
    private const EXPRESSION_MYSQL = "CASE WHEN consumed_at IS NULL THEN CONCAT(user_id, ':', purpose) END";
    private const EXPRESSION_SQLITE = "CASE WHEN consumed_at IS NULL THEN user_id || ':' || purpose END";

    public function up(): void
    {
        // Introspection guards that see GENERATED columns: CI4's
        // fieldExists reads PRAGMA table_info, which HIDES generated
        // columns (observed first-hand on this batch's SQLite lane — the
        // guard never saw the column it had added, then re-added it:
        // "duplicate column name"). table_xinfo (SQLite) / SHOW COLUMNS
        // (MySQL) see them.
        if (! $this->columnExists()) {
            $table  = $this->db->escapeIdentifiers($this->db->DBPrefix . self::TABLE);
            $column = $this->db->escapeIdentifiers(self::COLUMN);

            if ($this->db->DBDriver === 'MySQLi') {
                // MySQL 8 / MariaDB 11: generated column, VIRTUAL (nothing
                // stored; the UNIQUE index is maintained on the fly).
                // Nullable BY DEFAULT — no NULL token in the ALTER (the
                // MariaDB 11.4 syntax lesson from the CRE-01 batch).
                $this->db->query(
                    'ALTER TABLE ' . $table
                    . ' ADD COLUMN ' . $column . ' VARCHAR(64) GENERATED ALWAYS AS (' . self::EXPRESSION_MYSQL . ') VIRTUAL',
                );
            } else {
                // SQLite 3.31+: VIRTUAL generated column; no NULL token in
                // the ALTER TABLE grammar (always nullable).
                $this->db->query(
                    'ALTER TABLE ' . $table
                    . ' ADD COLUMN ' . $column . ' VARCHAR(64) GENERATED ALWAYS AS (' . self::EXPRESSION_SQLITE . ') VIRTUAL',
                );
            }
        }

        if ($this->uniqueIndexNames() === []) {
            // Raw CREATE UNIQUE INDEX on both engines: the Forge's
            // processIndexes path builds its column list from the same
            // table_info-shaped introspection that hides generated
            // columns, so the index never landed through it (observed
            // first-hand this batch). Portable SQL, guarded above.
            $this->db->query(
                'CREATE UNIQUE INDEX ' . $this->db->escapeIdentifiers(self::INDEX)
                . ' ON ' . $this->db->escapeIdentifiers($this->db->DBPrefix . self::TABLE)
                . ' (' . $this->db->escapeIdentifiers(self::COLUMN) . ')',
            );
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

        if ($this->columnExists()) {
            if ($this->db->DBDriver === 'MySQLi') {
                $this->db->query(
                    'ALTER TABLE ' . $this->db->escapeIdentifiers($this->db->DBPrefix . self::TABLE)
                    . ' DROP COLUMN ' . $this->db->escapeIdentifiers(self::COLUMN),
                );
            } else {
                // SQLite: the Forge's table-rebuild dropColumn reads the
                // same table_info-shaped field list that hides generated
                // columns — rebuild manually over the ORIGINAL column
                // list (id .. updated_at), preserving data and the
                // original keys.
                $this->db->query(
                    'ALTER TABLE ' . $this->db->escapeIdentifiers($this->db->DBPrefix . self::TABLE)
                    . ' DROP COLUMN ' . $this->db->escapeIdentifiers(self::COLUMN),
                );
            }
        }
    }

    /**
     * Does the generated column exist? table_xinfo on SQLite (table_info
     * HIDES generated columns — the observed trap); SHOW COLUMNS on MySQL
     * (reports them).
     */
    private function columnExists(): bool
    {
        $this->db->resetDataCache();

        if ($this->db->DBDriver === 'MySQLi') {
            $rows = $this->db->query(
                'SHOW COLUMNS FROM ' . $this->db->escapeIdentifiers($this->db->DBPrefix . self::TABLE)
                . ' LIKE ?',
                [self::COLUMN],
            )->getResultArray();

            return $rows !== [];
        }

        $table = $this->db->protectIdentifiers($this->db->DBPrefix . self::TABLE);

        foreach ($this->db->query('PRAGMA table_xinfo(' . $table . ')')->getResultArray() as $column) {
            if ((string) ($column['name'] ?? '') === self::COLUMN) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every UNIQUE index whose column list is exactly [pending_token_key] —
     * by introspection, so the guard never depends on how an engine or the
     * table prefix named the index (the CRE-01 recipe).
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
