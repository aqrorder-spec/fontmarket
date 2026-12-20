<?php

declare(strict_types=1);

namespace Modules\Catalog\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * CAT-009 (MAY, Phase-6 growth opener): platform-curated public
 * collections. Two tables, owned by the Catalog module:
 *
 *   - collections: admin-curated showcase groups (slug unique, title,
 *     description, is_visible curation flag — hidden collections never
 *     resolve on the public read path).
 *   - collection_products: ordered (collection, product) map with a
 *     sort_order position (mirrors font_styles ordering semantics).
 *
 * The related-products half of CAT-009 is DERIVED, not stored: the public
 * detail read resolves transparent category/tag siblings (PRD §16.3
 * "Related fonts berdasarkan kategori/tag yang transparan") through the
 * existing map tables — no curation rows, no storage, no migration.
 *
 * Read-side discipline (ERN-1/ERN-4 lineage): the collection detail is ONE
 * ordered statement joining this map to published products; the listing
 * counts aggregate in ONE grouped statement.
 *
 * FKs: collections.id + products.id. Attach is allowed for products in ANY
 * status (pre-curation), but the READ side filters status = published —
 * the CAT-009 acceptance ("rekomendasi tidak boleh mengungkap produk yang
 * tidak published") is enforced at the read seam, not the write seam.
 *
 * Buyer wishlist-collections stay POST-MVP (PRD §4.2 / §6.11 ENG module
 * placeholders) — this table is the platform curation surface only.
 *
 * @covers CAT-009
 */
final class CreateCollections extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'slug' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'title' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'description' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'is_visible' => [
                'type'      => 'TINYINT',
                'constraint' => 1,
                'unsigned'  => true,
                'default'   => 1,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        // Public collections resolve by slug — unique.
        $this->forge->addUniqueKey('slug');
        // Index-page listing filter: visible collections only.
        $this->forge->addKey('is_visible');
        $this->forge->createTable('collections');

        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'collection_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'product_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'sort_order' => [
                'type'     => 'INT',
                'unsigned' => true,
                'default'  => 0,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        // One row per (collection, product) pairing.
        $this->forge->addUniqueKey(['collection_id', 'product_id']);
        // Ordered read path: collection members in curation order.
        $this->forge->addKey(['collection_id', 'sort_order']);
        $this->forge->addForeignKey('collection_id', 'collections', 'id');
        $this->forge->addForeignKey('product_id', 'products', 'id');
        $this->forge->createTable('collection_products');
    }

    public function down(): void
    {
        $this->forge->dropTable('collection_products', true);
        $this->forge->dropTable('collections', true);
    }
}
