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

    public function down(): void
    {
        $this->forge->dropTable('product_category_map', true);
        $this->forge->dropTable('product_tag_map', true);
    }
}
