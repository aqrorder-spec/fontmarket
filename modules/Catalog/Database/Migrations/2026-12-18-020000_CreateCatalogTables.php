<?php

declare(strict_types=1);

namespace Modules\Catalog\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Catalog module schema part 1 (CAT-001..009; PRD §10.2 table list).
 *
 * One migration, nine tables (PLAN.md §3 migration order step 4):
 *   categories / tags               — taxonomy lookup (CAT-003)
 *   font_families                   — family identity: family_name, foundry (CAT-001)
 *   font_styles                     — per-family styles with display order (CAT-002)
 *   font_metadata                   — glyph/language coverage + recorded source (CAT-004)
 *   products                        — commercial + governance half of the family product
 *   product_category_map / product_tag_map — taxonomy mappings (CAT-003)
 *   product_versions                — immutable change-trace snapshots (CAT-008)
 *
 * Conventions (CONVENTIONS.md + PRD §10.6, mirrors the Creator migration):
 * BIGINT unsigned PKs; FKs to users.id (Shield) with default RESTRICT;
 * utf8mb4 inherited from the connection charset (MySQLi Forge appends it;
 * no table attributes passed so the SQLite test lane stays portable);
 * statuses as plain VARCHAR validated by TransitionGuard (schema stays
 * CHECK-free per baseline); money as INT unsigned minor units + CHAR(3)
 * currency (ADR-0010); created_at/updated_at DATETIME.
 *
 * Index plan mirrors REA-MAP §10: UNIQUE(slug), UNIQUE products.font_family_id,
 * (creator_id, status), (status, published_at) + FKs. Plus a FULLTEXT index
 * over the product search columns — MySQL only (SQLite has no FULLTEXT;
 * guarded by platform check so the test lane stays green; ADR-0009).
 *
 * product_license_options (License part 2) lands separately in
 * 2026-12-18-0220 to keep the fixed PLAN §3 order.
 *
 * PRD-silent columns are marked "TBD (PRD silent)" in place.
 *
 * @covers CAT-001 CAT-002 CAT-003 CAT-004 CAT-007 CAT-008
 */
final class CreateCatalogTables extends Migration
{
    public function up(): void
    {
        // ----------------------------------------------------------------
        // categories (CAT-003)
        // ----------------------------------------------------------------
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
            'name' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'is_active' => [
                // Admin may deactivate a filter value without deleting it —
                // history-safe (CAT-003 "valid/aktif").
                'type'     => 'TINYINT',
                'constraint' => 1,
                'unsigned' => true,
                'default'  => 1,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('slug');
        $this->forge->createTable('categories');

        // ----------------------------------------------------------------
        // tags (CAT-003) — same shape as categories
        // ----------------------------------------------------------------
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
            'name' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'is_active' => [
                'type'     => 'TINYINT',
                'constraint' => 1,
                'unsigned' => true,
                'default'  => 1,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('slug');
        $this->forge->createTable('tags');

        // ----------------------------------------------------------------
        // font_families (CAT-001: family identity, 1:1 with a product)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'family_name' => [
                // PRD §6.3 attribute "family name"
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'foundry' => [
                // PRD §6.3 attribute "foundry"
                'type'       => 'VARCHAR',
                'constraint' => 191,
                'null'       => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->createTable('font_families');

        // ----------------------------------------------------------------
        // font_styles (CAT-002: per-family styles with display order)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'font_family_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'name' => [
                // e.g. "Regular", "Bold Italic"
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'weight' => [
                // Free descriptor — PRD lists the attribute but fixes no scale (TBD PRD-silent)
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'null'       => true,
            ],
            'width' => [
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'null'       => true,
            ],
            'slant' => [
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'null'       => true,
            ],
            'style' => [
                'type'       => 'VARCHAR',
                'constraint' => 64,
                'null'       => true,
            ],
            'sort_order' => [
                // Display order inside the family (CAT-002 acceptance)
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
        $this->forge->addKey(['font_family_id', 'sort_order']);
        $this->forge->addForeignKey('font_family_id', 'font_families', 'id');
        $this->forge->createTable('font_styles');

        // ----------------------------------------------------------------
        // font_metadata (CAT-004: glyph/language coverage + recorded source)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'font_family_id' => [
                // One metadata row per family (UNIQUE below)
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'classification' => [
                // serif|sans|mono|display|script|handwriting|variable|other (string enum)
                'type'       => 'VARCHAR',
                'constraint' => 32,
            ],
            'variable_axes' => [
                // JSON list of axis tags — PRD-silent on shape (TBD), validated at use case
                'type' => 'TEXT',
                'null' => true,
            ],
            'supported_scripts' => [
                // JSON list of script tags
                'type' => 'TEXT',
                'null' => true,
            ],
            'supported_languages' => [
                // JSON list of language tags
                'type' => 'TEXT',
                'null' => true,
            ],
            'glyph_coverage' => [
                // JSON object (coverage map) — TBD shape, PRD-silent
                'type' => 'TEXT',
                'null' => true,
            ],
            'opentype_features' => [
                // JSON list of OT feature tags (liga, kern, ...) "jika tersedia"
                'type' => 'TEXT',
                'null' => true,
            ],
            'metadata_source' => [
                // 'creator_input' | 'analysis' — CAT-004 acceptance (source recorded)
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'default'    => 'creator_input',
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('font_family_id');
        $this->forge->addForeignKey('font_family_id', 'font_families', 'id');
        $this->forge->createTable('font_metadata');

        // ----------------------------------------------------------------
        // products (CAT-001/006/007/008: the Font Family Product)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'creator_id' => [
                // IDOR anchor: creator mutates only own products (CAT-004 sibling rule)
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'font_family_id' => [
                // 1:1 — the product wraps exactly one family (UNIQUE below)
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'slug' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'display_name' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'short_description' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ],
            'full_description' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'design_story' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'usage_notes' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'price_amount_minor' => [
                // ADR-0010: integer minor units; NULL pair = price not configured yet
                'type'     => 'INT',
                'unsigned' => true,
                'null'     => true,
            ],
            'currency' => [
                'type'       => 'CHAR',
                'constraint' => 3,
                'null'       => true,
            ],
            'status' => [
                // draft|submitted|under_review|changes_requested|approved|published|suspended|rejected|archived
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'default'    => 'draft',
            ],
            'version' => [
                // Aggregate version; mirrors product_versions rows (CAT-008)
                'type'     => 'INT',
                'unsigned' => true,
                'default'  => 1,
            ],
            'published_at' => [
                // Governance stamps (PRD §6.3 attribute list)
                'type' => 'DATETIME',
                'null' => true,
            ],
            'archived_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('slug');
        $this->forge->addUniqueKey('font_family_id');
        // REA-MAP §10 index plan: (creator_id, status), (status, published_at)
        $this->forge->addKey(['creator_id', 'status']);
        $this->forge->addKey(['status', 'published_at']);
        $this->forge->addForeignKey('creator_id', 'users', 'id');
        $this->forge->addForeignKey('font_family_id', 'font_families', 'id');
        $this->forge->createTable('products');

        // ----------------------------------------------------------------
        // product_category_map (CAT-003)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'product_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'category_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
        ]);
        $this->forge->addPrimaryKey(['product_id', 'category_id']);
        $this->forge->addForeignKey('product_id', 'products', 'id');
        $this->forge->addForeignKey('category_id', 'categories', 'id');
        $this->forge->createTable('product_category_map');

        // ----------------------------------------------------------------
        // product_tag_map (CAT-003)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'product_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'tag_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
        ]);
        $this->forge->addPrimaryKey(['product_id', 'tag_id']);
        $this->forge->addForeignKey('product_id', 'products', 'id');
        $this->forge->addForeignKey('tag_id', 'tags', 'id');
        $this->forge->createTable('product_tag_map');

        // ----------------------------------------------------------------
        // product_versions (CAT-008: immutable change-trace snapshots)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'product_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'version' => [
                'type'     => 'INT',
                'unsigned' => true,
            ],
            'status' => [
                // Status at snapshot time (trace of state machine moves)
                'type'       => 'VARCHAR',
                'constraint' => 32,
            ],
            'snapshot' => [
                // JSON document of the full aggregate at this version
                'type' => 'MEDIUMTEXT',
                'null' => true,
            ],
            'change_summary' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
            ],
            'reason' => [
                // PRD §6.3 note: transition reason stored in history where applicable
                'type' => 'TEXT',
                'null' => true,
            ],
            'changed_by' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'created_at' => [
                // History rows are immutable: no updated_at, no soft deletes
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['product_id', 'version']);
        $this->forge->addForeignKey('product_id', 'products', 'id');
        $this->forge->addForeignKey('changed_by', 'users', 'id');
        $this->forge->createTable('product_versions');

        // ----------------------------------------------------------------
        // FULLTEXT search index over product search columns (MySQL only —
        // ADR-0009/DEC-018; guarded so the SQLite test lane stays portable).
        // ----------------------------------------------------------------
        if (str_starts_with((string) $this->db->getPlatform(), 'MySQL')) {
            $this->db->query(
                'ALTER TABLE `products` ADD FULLTEXT INDEX `products_search_ft` '
                . '(`display_name`, `short_description`, `full_description`)',
            );
        }
    }

    public function down(): void
    {
        if (str_starts_with((string) $this->db->getPlatform(), 'MySQL')) {
            $this->db->query('ALTER TABLE `products` DROP INDEX `products_search_ft`');
        }

        // Reverse order: versions -> maps -> products -> metadata -> styles -> families -> tags -> categories.
        $this->forge->dropTable('product_versions', true);
        $this->forge->dropTable('product_tag_map', true);
        $this->forge->dropTable('product_category_map', true);
        $this->forge->dropTable('products', true);
        $this->forge->dropTable('font_metadata', true);
        $this->forge->dropTable('font_styles', true);
        $this->forge->dropTable('font_families', true);
        $this->forge->dropTable('tags', true);
        $this->forge->dropTable('categories', true);
    }
}
