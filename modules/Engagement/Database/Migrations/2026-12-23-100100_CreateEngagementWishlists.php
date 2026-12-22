<?php

declare(strict_types=1);

namespace Modules\Engagement\Database\Migrations;

use CodeIgniter\Database\Migration;
use Modules\Engagement\Config\EngagementRules;

/**
 * Engagement wishlist tables (PRD v2.2 §6.11 ENG; activated per
 * ADR-0026, 2026-12-23; fixed timestamp 2026-12-23-1001).
 *
 * `wishlists` — owner-scoped collections, default visibility PRIVATE
 * (switchable to PUBLIC by the owner; read access decided at read time
 * by WishlistVisibilityPolicy — never cached at share time).
 *
 * `wishlist_items` — pure reference rows (wishlist_id, product_id):
 * the tables carry NO product truth (no price/name copies — cards
 * resolve live through the Catalog PublishedProductQueryInterface seam
 * so deleted or unpublished products can never appear purchasable).
 * One pair per (wishlist, product) via UNIQUE; removal is a plain row
 * delete (no moderation evidence lives on the value table). Append-only
 * child: created_at only (coupon_redemptions pattern).
 *
 * Conventions (CONVENTIONS.md + PRD §10.6, mirrors sibling migrations):
 * BIGINT unsigned PKs; FKs RESTRICT; utf8mb4 inherited from the
 * connection charset; plain VARCHAR discriminator for visibility; owner
 * follows the Shield users.id INT(11) unsigned pair-type rule while
 * products/wishlists are BIGINT(20) unsigned.
 *
 * @covers ENG-004 ENG-005
 */
final class CreateEngagementWishlists extends Migration
{
    public function up(): void
    {
        // ----------------------------------------------------------------
        // wishlists (ENG-004; PRD §10.5)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'owner_id' => [
                // users.id (INT(11) unsigned — Shield FK pair-type rule).
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
            ],
            'name' => [
                'type'       => 'VARCHAR',
                'constraint' => EngagementRules::WISHLIST_NAME_MAX_LENGTH,
            ],
            'visibility' => [
                // 'private' (default) | 'public' (WishlistVisibility).
                'type'       => 'VARCHAR',
                'constraint' => 16,
                'default'    => 'private',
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
        // Owner listing lane.
        $this->forge->addKey(['owner_id', 'id']);
        $this->forge->addForeignKey('owner_id', 'users', 'id', '', 'RESTRICT');

        $this->forge->createTable('wishlists');

        // ----------------------------------------------------------------
        // wishlist_items (ENG-005; PRD §10.5)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'wishlist_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'product_id' => [
                // products.id (BIGINT(20) unsigned — catalog FK pair-type rule).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);

        $this->forge->addPrimaryKey('id');
        // ADR-0026 §7: one product reference per wishlist.
        $this->forge->addUniqueKey(['wishlist_id', 'product_id']);
        $this->forge->addForeignKey('wishlist_id', 'wishlists', 'id', '', 'RESTRICT');
        $this->forge->addForeignKey('product_id', 'products', 'id', '', 'RESTRICT');

        $this->forge->createTable('wishlist_items');
    }

    public function down(): void
    {
        $this->forge->dropTable('wishlist_items', true);
        $this->forge->dropTable('wishlists', true);
    }
}
