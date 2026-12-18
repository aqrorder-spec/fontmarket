<?php

declare(strict_types=1);

namespace Modules\Cart\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Cart module schema (CHK-001..006; PRD §6.5 / §10.2 table list).
 *
 * Two tables (PLAN.md §3 migration order step 7 — fixed prefix 0500 lands
 * after users/products/product_license_options so every FK target exists):
 *
 *   carts     — ONE row per buyer (UNIQUE user_id) + the currency resolved
 *               from the first item (CHAR(3) NULL until then; the cart stays
 *               single-currency — mixed-currency policy TBD, DEC-008).
 *   cart_items— one row per (cart, product, license option) with a
 *               quantity (INT UNSIGNED default 1).
 *
 * ⚠ NO PRICE COLUMNS ANYWHERE (CHK-002 — recorded decision): the cart
 * stores identifiers + quantity only. Unit prices/totals are resolved
 * server-side at read/checkout time through the Catalog pricing seam; a
 * stored price would be a stale-price hazard and a browser-trust hazard
 * (FRONTEND-DATA-01/02).
 *
 * Conventions (mirrors the Catalog migration): BIGINT unsigned PKs; FKs
 * with default RESTRICT (delete-order enforced by the cleanup batch:
 * items before carts); utf8mb4 inherited from the connection charset (no
 * table attributes passed so the SQLite test lane stays portable);
 * created_at/updated_at DATETIME; no soft deletes (expiry is the TTL batch
 * purge, CHK-006).
 *
 * Index plan: UNIQUE carts.user_id; UNIQUE (cart_id, product_id,
 * license_option_id) — the merge-key for add-to-cart upsert; KEY cart_id is
 * declared explicitly per the module spec (covered by the unique prefix,
 * kept as the documented cart-scoped access path).
 *
 * @covers CHK-001 CHK-002 CHK-003 CHK-004 CHK-006
 */
final class CreateCartTables extends Migration
{
    public function up(): void
    {
        // ----------------------------------------------------------------
        // carts (CHK-001: one cart per user)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'user_id' => [
                // IDOR anchor: the cart is always read/written scoped to
                // this user id (one cart per user, UNIQUE below).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'currency' => [
                // Resolved from the first item; NULL until then (CHK-001:
                // single-currency cart; CHAR(3) ISO-4217, ADR-0010).
                'type'       => 'CHAR',
                'constraint' => 3,
                'null'       => true,
            ],
            'created_at' => [
                // updated_at drives the TTL cleanup cutoff (CHK-006).
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('user_id');
        $this->forge->addForeignKey('user_id', 'users', 'id');
        $this->forge->createTable('carts');

        // ----------------------------------------------------------------
        // cart_items (CHK-003: identifiers + quantity only — no price
        // columns anywhere, CHK-002)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'cart_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'product_id' => [
                // FK → products.id (Catalog module table).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'license_option_id' => [
                // FK → product_license_options.id (Catalog-owned License
                // part 2 table).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'quantity' => [
                'type'     => 'INT',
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
        // Merge key: re-adding the same (product, license option) upserts
        // the quantity instead of duplicating rows (CHK-003).
        $this->forge->addUniqueKey(['cart_id', 'product_id', 'license_option_id']);
        $this->forge->addKey('cart_id');
        $this->forge->addForeignKey('cart_id', 'carts', 'id');
        $this->forge->addForeignKey('product_id', 'products', 'id');
        $this->forge->addForeignKey('license_option_id', 'product_license_options', 'id');
        $this->forge->createTable('cart_items');
    }

    public function down(): void
    {
        // Reverse order: items first (FK RESTRICT), then carts.
        $this->forge->dropTable('cart_items', true);
        $this->forge->dropTable('carts', true);
    }
}
