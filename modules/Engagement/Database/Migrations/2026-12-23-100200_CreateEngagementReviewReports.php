<?php

declare(strict_types=1);

namespace Modules\Engagement\Database\Migrations;

use CodeIgniter\Database\Migration;
use Modules\Engagement\Config\EngagementRules;

/**
 * Engagement review reports table (PRD v2.2 §6.11 ENG; activated per
 * ADR-0026, 2026-12-23; fixed timestamp 2026-12-23-1002).
 *
 * `review_reports` — one report per (review, reporter) via UNIQUE
 * (ADR-0026 §6): a report joins the moderation queue (status open) and
 * NEVER auto-suspends a review; moderator resolution
 * (dismissed/confirmed) preserves actor, reason and timestamp on the
 * row — resolved reports are immutable history and rows are never
 * deleted (no cascading deletes on moderation evidence).
 *
 * Conventions (CONVENTIONS.md + PRD §10.6, mirrors sibling migrations):
 * BIGINT unsigned PKs; FKs RESTRICT; utf8mb4 inherited from the
 * connection charset; statuses as plain VARCHAR validated in the
 * domain; reporters follow the Shield users.id INT(11) unsigned
 * pair-type rule while reviews are BIGINT(20) unsigned.
 *
 * @covers ENG-003
 */
final class CreateEngagementReviewReports extends Migration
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
            'review_id' => [
                // reviews.id (BIGINT(20) unsigned).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'reporter_id' => [
                // users.id (INT(11) unsigned — Shield FK pair-type rule).
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
            ],
            'reason' => [
                'type'       => 'VARCHAR',
                'constraint' => EngagementRules::REPORT_REASON_MAX_LENGTH,
            ],
            'details' => [
                'type'       => 'VARCHAR',
                'constraint' => EngagementRules::REPORT_DETAILS_MAX_LENGTH,
                'null'       => true,
            ],
            'status' => [
                // 'open' | 'dismissed' | 'confirmed' (ReviewReportStatus).
                'type'       => 'VARCHAR',
                'constraint' => 16,
            ],
            'moderated_by' => [
                // users.id of the resolving moderator (null until resolution).
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => true,
            ],
            'moderation_reason' => [
                'type'       => 'VARCHAR',
                'constraint' => EngagementRules::MODERATION_REASON_MAX_LENGTH,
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
        ]);

        $this->forge->addPrimaryKey('id');
        // ADR-0026 §6: one report per (review, reporter).
        $this->forge->addUniqueKey(['review_id', 'reporter_id']);
        // Moderation queue lane (open reports, newest first).
        $this->forge->addKey(['status', 'id']);
        // Per-review evidence view lane.
        $this->forge->addKey('review_id');
        $this->forge->addForeignKey('review_id', 'reviews', 'id', '', 'RESTRICT');
        $this->forge->addForeignKey('reporter_id', 'users', 'id', '', 'RESTRICT');
        $this->forge->addForeignKey('moderated_by', 'users', 'id', '', 'RESTRICT');

        $this->forge->createTable('review_reports');
    }

    public function down(): void
    {
        $this->forge->dropTable('review_reports', true);
    }
}
