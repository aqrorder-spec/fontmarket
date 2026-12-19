<?php

declare(strict_types=1);

namespace Modules\License\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * License part 3 (LIC-003..LIC-006; PLAN.md §3 migration order step 11):
 * license_snapshots + entitlements.
 *
 * FK discipline (PRD §8.3): orders/order_items (Order module, 0700) and
 * asset_versions (Asset module, 0300) are owned by other modules — the FK
 * reference here is a DATABASE-level dependency only (fixed migration order
 * 0900 runs after 0700/0300); PHP-level consumption goes exclusively
 * through the frozen Order contracts in Modules\Order\Application\Contracts.
 *
 * Snapshot discipline (invariant 11 + LIC-002 checkout snapshot): the item's
 * frozen license_snapshot payload is re-persisted verbatim as
 * license_snapshots.terms_snapshot (JSON TEXT) with the effective price
 * basis at purchase; later template/fee/price edits never mutate it.
 *
 * template_version NEEDS_REVIEW: migration 2026-12-18-014000_CreateLicenseTemplates
 * was verified to carry NO version column (part 1 predates versioned
 * templates), so template_version is sourced from the frozen order item's
 * license_snapshot payload key 'template_version' when the checkout snapshot
 * carries one; NULL = the purchased terms are identified by the immutable
 * terms_snapshot content alone (LIC-006 "versi terms" is then satisfied by
 * the frozen content itself). A future part-1 version column can feed this
 * column without schema change.
 *
 * Idempotency: entitlements.order_item_id is UNIQUE — one entitlement per
 * order item (invariant 6: duplicate order.paid replays never double-issue).
 *
 * Charset/utf8mb4 and CHECK-free statuses follow the sibling migrations;
 * no soft deletes (entitlement history is never removed — LIC-005).
 *
 * @covers LIC-003 LIC-004 LIC-005 LIC-006
 */
final class CreateLicenseSnapshotsEntitlements extends Migration
{
    public function up(): void
    {
        // ----------------------------------------------------------------
        // license_snapshots (LIC-002 tail + LIC-003 basis)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'order_item_id' => [
                // One snapshot per order item (the item's frozen terms basis).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'license_option_id' => [
                // product_license_options.id (License part 2, 0220).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'license_template_id' => [
                // license_templates.id (License part 1, 0140).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'terms_snapshot' => [
                // JSON TEXT: template name/description/usage limits + version
                // at purchase (verbatim frozen payload; never mutated).
                'type' => 'TEXT',
                'null' => false,
            ],
            'currency' => [
                'type'       => 'CHAR',
                'constraint' => 3,
                'null'       => false,
            ],
            'price_minor' => [
                // Effective per-unit price basis at purchase (ADR-0010 int minor).
                'type'     => 'INT',
                'unsigned' => true,
                'null'     => false,
            ],
            'template_version' => [
                // See class docblock: sourced from the frozen snapshot payload;
                // NULL while part 1 carries no version column.
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'null'       => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);

        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('order_item_id');
        $this->forge->addForeignKey('order_item_id', 'order_items', 'id');
        $this->forge->addForeignKey('license_option_id', 'product_license_options', 'id');
        $this->forge->addForeignKey('license_template_id', 'license_templates', 'id');
        $this->forge->createTable('license_snapshots', true);

        // ----------------------------------------------------------------
        // entitlements (LIC-003)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'buyer_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'order_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'order_item_id' => [
                // UNIQUE: idempotent issuance (invariant 6).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'product_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'asset_version_id' => [
                // NULL = purchase not pinned to a concrete asset version
                // (product without attached version at purchase time).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'license_snapshot_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'status' => [
                // EntitlementStatus machine: active|revoked (LIC-005).
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'null'       => false,
                'default'    => 'active',
            ],
            'status_reason' => [
                // Manual revocation/re-instatement reason (DEC-012 policy TBD).
                'type'       => 'VARCHAR',
                'constraint' => 191,
                'null'       => true,
            ],
            'status_changed_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'updated_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);

        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('order_item_id');
        // Buyer-facing purchase library read path (LIC-004).
        $this->forge->addKey('buyer_id');
        $this->forge->addKey('product_id');
        $this->forge->addKey('order_id');
        // STR-008 authorization lookup: active entitlement by asset version.
        $this->forge->addKey(['asset_version_id', 'status']);
        $this->forge->addForeignKey('buyer_id', 'users', 'id');
        $this->forge->addForeignKey('order_id', 'orders', 'id');
        $this->forge->addForeignKey('order_item_id', 'order_items', 'id');
        $this->forge->addForeignKey('product_id', 'products', 'id');
        $this->forge->addForeignKey('asset_version_id', 'asset_versions', 'id');
        $this->forge->addForeignKey('license_snapshot_id', 'license_snapshots', 'id');
        $this->forge->createTable('entitlements', true);
    }

    public function down(): void
    {
        // Drop entitlements first (FK -> license_snapshots).
        $this->forge->dropTable('entitlements', true);
        $this->forge->dropTable('license_snapshots', true);
    }
}
