<?php

declare(strict_types=1);

namespace Modules\Order\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Order module schema (PAY-001; CHK-003/CHK-004; PRD §10.7 table list).
 *
 * One migration, three tables (PLAN.md §3 migration order step: fixed
 * timestamp 2026-12-18-0700 so users (0001), products (0200),
 * product_license_options (0220) and asset_versions (0300) exist before
 * the order FKs):
 *   orders                  — the immutable money/identity snapshot + the
 *                             mutable status/paid_at pair; UNIQUE
 *                             idempotency_key (CHK-004) and UNIQUE
 *                             order_number (FM-<OpaqueId>)
 *   order_items             — frozen per-line snapshots: product/creator
 *                             identity, license terms JSON, asset version
 *                             pin, money block (CHK-003/LIC-002)
 *   order_status_histories  — append-only transition trace (invariant 12)
 *
 * Conventions (CONVENTIONS.md + PRD §10.6, mirrors sibling migrations):
 * BIGINT unsigned PKs; FKs default RESTRICT; utf8mb4 inherited from the
 * connection charset (no table attributes so the SQLite test lane stays
 * portable); statuses as plain VARCHAR validated by TransitionGuard
 * (schema stays CHECK-free per baseline); money as INT unsigned minor
 * units + CHAR(3) currency on every record (ADR-0010); DATETIME
 * timestamps.
 *
 * Immutability discipline (CHK-003): orders/order_items money and identity
 * columns have NO update path in application code — only status,
 * paid_at, updated_at (orders) and created_at (children) ever change
 * after insert. order_items/order_status_histories are insert-only
 * children (created_at only, no updated_at, no soft deletes — records
 * preserved per PRD §10.6).
 *
 * @covers PAY-001 CHK-003 CHK-004
 */
final class CreateOrderTables extends Migration
{
    public function up(): void
    {
        // ----------------------------------------------------------------
        // orders (PAY-001; PRD §10.7)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'order_number' => [
                // "FM-" + 22-char OpaqueId = 25 chars; headroom to 30
                // for future reference schemes (server-generated only).
                'type'       => 'VARCHAR',
                'constraint' => 30,
            ],
            'buyer_id' => [
                // IDOR anchor: buyer scope filters every read by this id.
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'status' => [
                // pending_payment|paid|fulfilled|completed|partially_refunded|
                // refunded|disputed|expired|cancelled|payment_failed
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'default'    => 'pending_payment',
            ],
            'currency' => [
                // ISO-4217 for every minor amount on this order.
                'type'       => 'CHAR',
                'constraint' => 3,
            ],
            'subtotal_minor' => [
                // Sum(item unit_price * quantity) at placement (immutable).
                'type'     => 'INT',
                'unsigned' => true,
            ],
            'discount_minor' => [
                // Order-level discount share (0 default; DEC-010 policy TBD).
                'type'     => 'INT',
                'unsigned' => true,
                'default'  => 0,
            ],
            'fee_minor' => [
                // Platform fee snapshot basis (FIN-001 commission ledger).
                'type'     => 'INT',
                'unsigned' => true,
                'default'  => 0,
            ],
            'tax_minor' => [
                // Tax share (DEC-008: 0 default, TBD policy).
                'type'     => 'INT',
                'unsigned' => true,
                'default'  => 0,
            ],
            'total_minor' => [
                // subtotal - discount + fee + tax (immutable; unsigned —
                // validation rejects negative totals before insert).
                'type'     => 'INT',
                'unsigned' => true,
            ],
            'idempotency_key' => [
                // CHK-004: checkout-initiation key; replay returns the
                // original order, never a second one.
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'commission_config_snapshot' => [
                // JSON config version snapshot (FIN-001) — Checkout fills
                // it; NULL until then.
                'type' => 'TEXT',
                'null' => true,
            ],
            'placed_at' => [
                // Alias of created_at at placement (kept explicit for the
                // buyer-facing display + expiry window anchor).
                'type' => 'DATETIME',
                'null' => true,
            ],
            'paid_at' => [
                // Provider confirmation timestamp (markPaid only).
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
        $this->forge->addUniqueKey('order_number');
        $this->forge->addUniqueKey('idempotency_key');
        $this->forge->addKey('buyer_id');
        $this->forge->addKey('status');
        $this->forge->addKey(['status', 'paid_at']);
        $this->forge->addForeignKey('buyer_id', 'users', 'id');
        $this->forge->createTable('orders');

        // ----------------------------------------------------------------
        // order_items (CHK-003/LIC-002; PRD §10.7)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'order_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'product_id' => [
                // Catalog anchor (snapshot rows keep their own display copies).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'product_slug' => [
                // Receipt links (frozen at purchase time).
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'product_display_name' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'creator_id' => [
                // Creator identity snapshot (payout attribution basis).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'creator_display_name' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'license_option_id' => [
                // FK into product_license_options (Catalog 0220).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'license_snapshot' => [
                // Immutable license terms JSON: template name/description/
                // usage limits/version + price basis (CHK-003/LIC-002).
                'type' => 'TEXT',
            ],
            'asset_version_id' => [
                // Ready asset version backing fulfillment; NULL allowed —
                // the product may lack uploads at purchase time.
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'unit_price_minor' => [
                'type'     => 'INT',
                'unsigned' => true,
            ],
            'discount_minor' => [
                'type'     => 'INT',
                'unsigned' => true,
                'default'  => 0,
            ],
            'fee_minor' => [
                'type'     => 'INT',
                'unsigned' => true,
                'default'  => 0,
            ],
            'total_minor' => [
                // (unit - discount + fee) * quantity (immutable).
                'type'     => 'INT',
                'unsigned' => true,
            ],
            'quantity' => [
                // Digital goods default 1; seat licensing MAY raise later.
                'type'     => 'INT',
                'unsigned' => true,
                'default'  => 1,
            ],
            'created_at' => [
                // Insert-only child: no updated_at, no soft deletes.
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('order_id');
        $this->forge->addForeignKey('order_id', 'orders', 'id');
        $this->forge->addForeignKey('product_id', 'products', 'id');
        $this->forge->addForeignKey('creator_id', 'users', 'id');
        $this->forge->addForeignKey('license_option_id', 'product_license_options', 'id');
        $this->forge->addForeignKey('asset_version_id', 'asset_versions', 'id');
        $this->forge->createTable('order_items');

        // ----------------------------------------------------------------
        // order_status_histories (invariant 12; PRD §6.6 trace)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'order_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'from_status' => [
                // NULL on the initial placement row.
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'null'       => true,
            ],
            'to_status' => [
                'type'       => 'VARCHAR',
                'constraint' => 32,
            ],
            'actor_id' => [
                // Acting user when the move is human-driven; NULL for
                // provider/scheduler-driven moves.
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'reason' => [
                // Human-readable context; no secrets ever (PRD §14.1 L6).
                'type'       => 'VARCHAR',
                'constraint' => 191,
                'null'       => true,
            ],
            'provider_reference' => [
                // markPaid context only; the reference itself, never
                // provider secrets/tokens.
                'type'       => 'VARCHAR',
                'constraint' => 191,
                'null'       => true,
            ],
            'created_at' => [
                // Append-only child: no updated_at, no soft deletes.
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['order_id', 'created_at']);
        $this->forge->addForeignKey('order_id', 'orders', 'id');
        $this->forge->addForeignKey('actor_id', 'users', 'id');
        $this->forge->createTable('order_status_histories');
    }

    public function down(): void
    {
        // Reverse order: histories -> items -> orders.
        $this->forge->dropTable('order_status_histories', true);
        $this->forge->dropTable('order_items', true);
        $this->forge->dropTable('orders', true);
    }
}
