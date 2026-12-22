<?php

declare(strict_types=1);

namespace Modules\Engagement\Database\Migrations;

use CodeIgniter\Database\Migration;
use Modules\Engagement\Config\EngagementRules;

/**
 * Engagement reviews table (PRD v2.2 §6.11 ENG; activated per ADR-0026,
 * 2026-12-23; fixed timestamp 2026-12-23-1000 so users (0001) and
 * products (0200) exist before the review FKs).
 *
 * `reviews` — one row per buyer review:
 *   - product_id/buyer_id are immutable after submission (ownership
 *     never arrives from a client field);
 *   - rating is a whole 1..5 star value (EngagementRules floor);
 *   - status is the pre-moderation state machine (pending/approved/
 *     rejected/suspended — TransitionGuard MAP in ReviewStatus);
 *   - moderation_reason/moderated_by/moderated_at preserve the decision
 *     evidence on the row (never erased by later transitions);
 *   - deleted_at is the owner soft-delete marker: the row survives as
 *     moderation evidence while disappearing from every public query.
 *
 * Conventions (CONVENTIONS.md + PRD §10.6, mirrors sibling migrations):
 * BIGINT unsigned PKs; FKs RESTRICT (no cascading deletes on moderation
 * evidence); utf8mb4 inherited from the connection charset (no table
 * attributes so the SQLite test lane stays portable); statuses as plain
 * VARCHAR validated in the domain; DATETIME timestamps; buyers follow
 * the Shield users.id INT(11) unsigned pair-type rule while products
 * are BIGINT(20) unsigned.
 *
 * Duplicate-review policy (ADR-0026 §4): UNIQUE(buyer_id, product_id) —
 * one review per buyer per product, enforced by the constraint (the
 * pre-insert lookup is advisory) and locked by the concurrency
 * regression test.
 *
 * @covers ENG-001
 */
final class CreateEngagementReviews extends Migration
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
                // products.id (BIGINT(20) unsigned — catalog FK pair-type rule).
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
            'rating' => [
                // Whole stars 1..5 (EngagementRules; rating_1..rating_5 summary lane).
                'type'     => 'INT',
                'unsigned' => true,
            ],
            'title' => [
                'type'       => 'VARCHAR',
                'constraint' => EngagementRules::REVIEW_TITLE_MAX_LENGTH,
                'null'       => true,
            ],
            'body' => [
                'type' => 'TEXT',
            ],
            'status' => [
                // 'pending' | 'approved' | 'rejected' | 'suspended' (ReviewStatus).
                'type'       => 'VARCHAR',
                'constraint' => 16,
            ],
            'moderation_reason' => [
                // Decision reason (required for reject/suspend; preserved evidence).
                'type'       => 'VARCHAR',
                'constraint' => EngagementRules::MODERATION_REASON_MAX_LENGTH,
                'null'       => true,
            ],
            'moderated_by' => [
                // users.id of the last moderator (null until first decision).
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => true,
            ],
            'moderated_at' => [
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
            'deleted_at' => [
                // Owner soft-delete marker (plain column — the row survives).
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);

        $this->forge->addPrimaryKey('id');
        // ADR-0026 §4 duplicate policy: one review per (buyer, product).
        $this->forge->addUniqueKey(['buyer_id', 'product_id']);
        // Public listing + rating aggregate lane (product, status).
        $this->forge->addKey(['product_id', 'status']);
        // Moderation queue lane.
        $this->forge->addKey(['status', 'id']);
        $this->forge->addForeignKey('product_id', 'products', 'id', '', 'RESTRICT');
        $this->forge->addForeignKey('buyer_id', 'users', 'id', '', 'RESTRICT');
        $this->forge->addForeignKey('moderated_by', 'users', 'id', '', 'RESTRICT');

        $this->forge->createTable('reviews');
    }

    public function down(): void
    {
        $this->forge->dropTable('reviews', true);
    }
}
