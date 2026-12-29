<?php

declare(strict_types=1);

namespace Modules\Creator\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * PM5-REM-02 (PM-AUD-05 PM5-CRE-01, 2026-12-29): the open-application
 * anchor — the ONLY schema path of the PM5-REM-02 batch.
 *
 * A first-time applicant's two concurrent submits raced through the
 * findLatestByUserId check-then-insert window and BOTH rows landed (the
 * audit's duplicate pending applications, PROVEN on MySQL). The "open"
 * rule — at most one application per user while the status is
 * submitted/under_review — moves INTO the database, the same rule
 * blocksNewSubmission() already encodes (no new policy; rejected
 * applicants keep their re-application path):
 *
 *   open_user_id BIGINT UNSIGNED NULL VIRTUAL generated column =
 *     CASE WHEN status IN ('submitted','under_review') THEN user_id END
 *   UNIQUE uk_creator_applications_open_user (open_user_id)
 *
 * NULL for terminal statuses (approved/rejected/suspended): multiple
 * NULLs stay distinct rows on MySQL, MariaDB and SQLite alike, so
 * decision history is preserved exactly as before.
 *
 * CI4 4.7.7's Forge cannot express a generated column → raw SQL per
 * engine (the PM4-ANA-01 recipe), idempotent by INTROSPECTION — the
 * column and the index are each guarded, never by a tracked history
 * row (the SQLite test lane runs migrations once per process AND lanes
 * re-run up() directly). down() drops the index first, then the column.
 *
 * @covers PM5-CRE-01
 */
final class AddCreatorApplicationOpenAnchor extends Migration
{
    private const TABLE  = 'creator_applications';
    private const COLUMN = 'open_user_id';
    private const INDEX  = 'uk_creator_applications_open_user';

    /**
     * The generated-column body — the one "open" rule, in the database.
     */
    private const EXPRESSION = "CASE WHEN status IN ('submitted','under_review') THEN user_id END";

    public function up(): void
    {
        // CI4 caches a table's field list per process (dataCache); a list read
        // before this migration ran would answer stale. Introspect live.
        $this->db->resetDataCache();

        if (! $this->db->fieldExists(self::COLUMN, self::TABLE)) {
            $table = $this->db->escapeIdentifiers($this->db->DBPrefix . self::TABLE);
            $column = $this->db->escapeIdentifiers(self::COLUMN);

            if ($this->db->DBDriver === 'MySQLi') {
                // MySQL 8 / MariaDB 11: generated column, VIRTUAL (nothing
                // stored; the UNIQUE index is maintained on the fly).
                // Nullable BY DEFAULT — the explicit NULL tail is portable
                // on MySQL but a SYNTAX ERROR on MariaDB 11.4 (observed on
                // the Schema Contract Matrix's MariaDB leg: "right syntax
                // to use near 'NULL'"), so no NULL token rides the ALTER.
                $this->db->query(
                    'ALTER TABLE ' . $table
                    . ' ADD COLUMN ' . $column . ' BIGINT UNSIGNED GENERATED ALWAYS AS (' . self::EXPRESSION . ') VIRTUAL',
                );
            } else {
                // SQLite 3.31+: VIRTUAL generated column; no NULL token in
                // the ALTER TABLE grammar (always nullable), no UNSIGNED.
                $this->db->query(
                    'ALTER TABLE ' . $table
                    . ' ADD COLUMN ' . $column . ' BIGINT GENERATED ALWAYS AS (' . self::EXPRESSION . ') VIRTUAL',
                );
            }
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
     * Every UNIQUE index whose column list is exactly [open_user_id] — by
     * introspection, so the guard never depends on how an engine or the
     * table prefix named the index (the PM4-ANA-01 recipe).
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
