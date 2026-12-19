<?php

declare(strict_types=1);

namespace Modules\Catalog\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * License part 2 (CAT-006; PLAN.md §3 migration order step 5): the
 * product_license_options table, owned by the Catalog module.
 *
 * The table pairs a product with a platform-approved license template and
 * persists the creator-configured per-option state:
 *   - price_override INT UNSIGNED NULL — integer minor units (ADR-0010);
 *     NULL = no override (base product price applies; PRD fixes no further
 *     semantics — checkout-time snapshot discipline lives in the
 *     Cart/Checkout/Order modules per CHK-002/003).
 *   - is_default / is_active BOOL flags.
 *
 * FKs: products.id (Catalog-owned) + license_templates.id (License part 1,
 * migration 2026-12-18-0140 — merged before this branch per PLAN §0).
 * Template ids are validated at the use-case boundary through the frozen
 * License module seam (LicenseOptionQueryInterface) — this migration only
 * carries the relational shape (PRD §8.3: no cross-module model reads).
 *
 * Charset/utf8mb4 and CHECK-free statuses follow the sibling migrations;
 * no soft deletes (current configuration rows, replaced wholesale).
 *
 * @covers CAT-006
 */
final class CreateProductLicenseOptions extends Migration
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
            'product_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'license_template_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'price_override' => [
                'type'     => 'INT',
                'unsigned' => true,
                'null'     => true,
            ],
            'is_default' => [
                'type'     => 'TINYINT',
                'constraint' => 1,
                'unsigned' => true,
                'default'  => 0,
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
        // One row per (product, license template) pairing.
        $this->forge->addUniqueKey(['product_id', 'license_template_id']);
        // Buyer-facing read path: active options for a product (CAT-006).
        $this->forge->addKey(['product_id', 'is_active']);
        $this->forge->addForeignKey('product_id', 'products', 'id');
        $this->forge->addForeignKey('license_template_id', 'license_templates', 'id');
        $this->forge->createTable('product_license_options');
    }

    public function down(): void
    {
        $this->forge->dropTable('product_license_options', true);
    }
}
