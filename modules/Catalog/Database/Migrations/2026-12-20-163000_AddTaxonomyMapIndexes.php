<?php

declare(strict_types=1);

namespace Modules\Catalog\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Phase-6 performance opener (CAT-009 batch): index the taxonomy map
 * tables on the taxonomy column (category_id / tag_id).
 *
 * The related-products derivation (DatabaseRelatedProductRead) joins
 * product_category_map / product_tag_map ON the taxonomy column — the
 * existing composite PRIMARY KEY (product_id, category_id) serves the
 * product_id prefix, but the reverse lookup (all products sharing a
 * category) had no index on either driver-except-MySQL-FK (MySQL
 * auto-indexes FK columns; SQLite does NOT — the local lane full-scanned
 * the map for every category join).
 *
 * The EXPLAIN evidence lane (tests/integration/Modules/Catalog/
 * ExplainPlanTest.php) locked this gap: the m2/t2 joins reported SCAN
 * without an index on SQLite; with these keys every constituent hot
 * statement runs SEARCH ... USING INDEX on both drivers.
 *
 * MySQL note: the FK auto-index on the column makes this key redundant
 * there (harmless duplicate); SQLite gains the actual lookup index.
 *
 * @covers CAT-009
 */
final class AddTaxonomyMapIndexes extends Migration
{
    public function up(): void
    {
        $this->forge->addKey('category_id');
        $this->forge->processIndexes('product_category_map');

        $this->forge->addKey('tag_id');
        $this->forge->processIndexes('product_tag_map');
    }

    /**
     * DB-MIG-001 fix (ADR-0028, audit @ a9d1743c): rollback drops ONLY
     * the two reverse-lookup indexes created by up() — NEVER the mapping
     * tables (data loss) and never MySQL's FK-covering auto indexes
     * (errno 1553).
     *
     * Index naming: processIndexes-created keys are named
     * {DBPrefix}{table}_{column} on BOTH drivers (CI4 builds the name
     * from the PREFIXED table), so the drop uses the same prefixed name.
     * MySQL drops only when the index actually exists (the FK may already
     * manage its own covering index); SQLite gets IF EXISTS for idempotent
     * rollback.
     */
    public function down(): void
    {
        $this->dropReverseLookupIndex('product_category_map', $this->db->DBPrefix . 'product_category_map_category_id');
        $this->dropReverseLookupIndex('product_tag_map', $this->db->DBPrefix . 'product_tag_map_tag_id');
    }

    private function dropReverseLookupIndex(string $table, string $indexName): void
    {
        $prefixed = $this->db->DBPrefix . $table;

        if ($this->db->DBDriver === 'MySQLi') {
            $rows = $this->db->query(
                'SHOW INDEX FROM ' . $this->db->escapeIdentifiers($prefixed)
                . ' WHERE Key_name = ' . $this->db->escape($indexName),
            )->getResultArray();

            if ($rows === []) {
                return; // Nothing this migration created; the FK's own covering index stays untouched.
            }

            $this->db->query(
                'ALTER TABLE ' . $this->db->escapeIdentifiers($prefixed)
                . ' DROP INDEX ' . $this->db->escapeIdentifiers($indexName),
            );

            return;
        }

        $this->db->query(
            'DROP INDEX IF EXISTS ' . $this->db->escapeIdentifiers($indexName),
        );
    }
}
