<?php

declare(strict_types=1);

namespace Modules\Promotion\Database\Migrations;

use CodeIgniter\Database\Migration;
use Modules\Promotion\Config\PromotionRules;

/**
 * Promotion module schema (PRD §6.10 MKT — coupon core; approved Phase-6
 * batch 2026-12-21; PRD §10.5 table list: `coupons`, `coupon_redemptions`).
 *
 * Two tables (fixed timestamp 2026-12-21-1640 so users (0001), orders
 * (0700) exist before the coupon FKs):
 *   coupons              — admin-authored discount rules: UNIQUE code,
 *                          percentage|fixed discriminator, usage limits
 *                          (global + per-user), validity window, minimum
 *                          cart amount, eligible license template list
 *                          (JSON), is_active switch
 *   coupon_redemptions   — insert-only usage ledger: UNIQUE(order_id)
 *                          (idempotent recording, one coupon per order),
 *                          code + rules snapshots AT REDEMPTION TIME
 *                          (PRD: promo stored in the order snapshot),
 *                          buyer for per-user counting
 *
 * Conventions (CONVENTIONS.md + PRD §10.6, mirrors sibling migrations):
 * BIGINT unsigned PKs; FKs RESTRICT (a coupon's ledger must survive order
 * deletions conceptually — and vice versa); utf8mb4 inherited from the
 * connection charset (no table attributes so the SQLite test lane stays
 * portable); statuses/plain discriminators as VARCHAR validated in the
 * domain; money as INT unsigned minor units (ADR-0010); bool as INT 1/0
 * (int-bool cast rule); DATETIME timestamps.
 *
 * @covers MKT-001 MKT-002 MKT-003
 */
final class CreatePromotionTables extends Migration
{
    public function up(): void
    {
        // ----------------------------------------------------------------
        // coupons (MKT-001; PRD §10.5)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'code' => [
                // Normalized uppercase (PromotionRules grammar); UNIQUE.
                'type'       => 'VARCHAR',
                'constraint' => PromotionRules::CODE_MAX_LENGTH,
            ],
            'discount_type' => [
                // 'percentage' | 'fixed' (DiscountType).
                'type'       => 'VARCHAR',
                'constraint' => PromotionRules::DISCOUNT_TYPE_MAX_LENGTH,
            ],
            'discount_value' => [
                // Percent points (1..100) or minor units (fixed).
                'type'     => 'INT',
                'unsigned' => true,
            ],
            'usage_limit_global' => [
                // Total redemptions allowed (NULL = unlimited).
                'type'     => 'INT',
                'unsigned' => true,
                'null'     => true,
            ],
            'usage_limit_per_user' => [
                // Per-buyer redemptions allowed (NULL = unlimited).
                'type'     => 'INT',
                'unsigned' => true,
                'null'     => true,
            ],
            'min_cart_amount_minor' => [
                // Order-subtotal floor (NULL = none).
                'type'     => 'INT',
                'unsigned' => true,
                'null'     => true,
            ],
            'eligible_license_templates' => [
                // JSON list of license_template ids (NULL = all eligible).
                'type' => 'TEXT',
                'null' => true,
            ],
            'starts_at' => [
                // Validity window start (NULL = open).
                'type' => 'DATETIME',
                'null' => true,
            ],
            'ends_at' => [
                // Validity window end (NULL = open).
                'type' => 'DATETIME',
                'null' => true,
            ],
            'is_active' => [
                // Admin deactivation switch (int-bool rule).
                'type'    => 'INT',
                'constraint' => 1,
                'default' => 1,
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
        $this->forge->addUniqueKey('code');

        $this->forge->createTable('coupons');

        // ----------------------------------------------------------------
        // coupon_redemptions (MKT-002/004; PRD §10.5)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'coupon_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'order_id' => [
                // UNIQUE: one coupon per placed order + idempotent
                // recording on replayed confirms.
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'buyer_id' => [
                // users.id (INT(11) unsigned — Shield FK pair-type rule).
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
            ],
            'code_snapshot' => [
                // Coupon code at redemption time (ledger readability).
                'type'       => 'VARCHAR',
                'constraint' => PromotionRules::CODE_MAX_LENGTH,
            ],
            'discount_minor' => [
                // Discount share applied to the order (immutable fact).
                'type'     => 'INT',
                'unsigned' => true,
            ],
            'coupon_snapshot' => [
                // JSON rules snapshot at redemption time.
                'type' => 'TEXT',
            ],
            'created_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);

        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('order_id');
        // Per-user counting lane (coupon_id, buyer_id).
        $this->forge->addKey(['coupon_id', 'buyer_id']);
        $this->forge->addForeignKey('coupon_id', 'coupons', 'id', '', 'RESTRICT');
        $this->forge->addForeignKey('order_id', 'orders', 'id', '', 'RESTRICT');
        $this->forge->addForeignKey('buyer_id', 'users', 'id', '', 'RESTRICT');

        $this->forge->createTable('coupon_redemptions');
    }

    public function down(): void
    {
        $this->forge->dropTable('coupon_redemptions', true);
        $this->forge->dropTable('coupons', true);
    }
}
