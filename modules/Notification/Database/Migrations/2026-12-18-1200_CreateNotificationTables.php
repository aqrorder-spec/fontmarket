<?php

declare(strict_types=1);

namespace Modules\Notification\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Notification module schema (PRD §6.13 NOT; REA-MAP §3 module 15; ADR-0011).
 *
 * One migration, three tables (fixed PLAN §3 migration order, module 15):
 *   outbox_events           — transactional outbox storage: the REAL
 *                             Common\Contracts\OutboxInterface target. Rows
 *                             are inserted INSIDE the writer's transaction
 *                             (invariant 15) and drained post-commit by
 *                             `spark outbox:process`.
 *   notification_templates  — versioned email templates. UNIQUE(template_key,
 *                             version): the latest version of a key wins;
 *                             superseded versions stay as inactive history
 *                             rows. DEC-013: ships EMPTY of business copy —
 *                             code-side neutral fallbacks cover absent keys.
 *   notification_attempts   — delivery attempts per outbox row (email audit
 *                             trail). Recipient addresses are operational
 *                             delivery data (PII note: keep out of analytics /
 *                             logs beyond this table).
 *
 * Conventions (mirror the Catalog/License migrations): BIGINT unsigned PKs;
 * utf8mb4 inherited from the connection charset (MySQLi Forge appends it; no
 * table attributes passed so the SQLite test lane stays portable); statuses as
 * plain VARCHAR validated by PHP enums (schema stays CHECK-free per baseline);
 * created_at/updated_at DATETIME (attempts keep a created_at only — immutable
 * log rows).
 *
 * NEEDS_REVIEW (ADR-0014): PRD §6.13 prescribes queue-backed dispatch; the
 * codeigniter4/queue package is required in composer.json but absent from this
 * authoring sandbox (WAV-01). The synchronous drain (spark outbox:process)
 * is the authored MVP posture; the queue-backed integration is a post-install
 * step and its API is intentionally NOT guessed here.
 */
final class CreateNotificationTables extends Migration
{
    public function up(): void
    {
        // ----------------------------------------------------------------
        // outbox_events (transactional outbox; ADR-0011)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'event_id' => [
                // 'OE-' + Common\Identity\OpaqueId::generate() (22 chars) => 25 total
                'type'       => 'VARCHAR',
                'constraint' => 40,
            ],
            'event_name' => [
                // module.entity_action convention, e.g. 'catalog.product_published'
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'aggregate_id' => [
                // stringified aggregate id (kernel contract: int|string)
                'type'       => 'VARCHAR',
                'constraint' => 64,
            ],
            'occurred_at' => [
                'type' => 'DATETIME',
            ],
            'source_module' => [
                // prefix before the first dot of event_name ('order', 'finance');
                // NULL for dotless names
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'null'       => true,
            ],
            'schema_version' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
                'default'    => 1,
            ],
            'payload' => [
                // JSON document; ids + amounts only (no PII/secrets — PRD §6.12)
                'type' => 'TEXT',
            ],
            'status' => [
                // pending → processing → processed|failed (OutboxStatus enum)
                'type'       => 'VARCHAR',
                'constraint' => 20,
                'default'    => 'pending',
            ],
            'attempts' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
                'default'    => 0,
            ],
            'next_attempt_at' => [
                // retry deadline (exponential backoff) / processing lease
                'type' => 'DATETIME',
                'null' => true,
            ],
            'last_error' => [
                'type'       => 'VARCHAR',
                'constraint' => 500,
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
        $this->forge->addUniqueKey('event_id');
        $this->forge->addKey(['status', 'next_attempt_at']);
        $this->forge->addKey('event_name');
        $this->forge->createTable('outbox_events');

        // ----------------------------------------------------------------
        // notification_templates (versioned email content; DEC-013: EMPTY)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'template_key' => [
                // e.g. 'email.order_receipt' (NotificationRules::MAP values)
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'name' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'subject' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'body_html' => [
                'type' => 'TEXT',
            ],
            'version' => [
                // 1 on first save, ++ on every content update (TemplateCrud)
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
                'default'    => 1,
            ],
            'is_active' => [
                // active on the latest version row; history rows are inactive
                'type'       => 'TINYINT',
                'constraint' => 1,
                'unsigned'   => true,
                'default'    => 1,
            ],
            'locale' => [
                // TBD (PRD silent): single-locale MVP, 'en' default
                'type'       => 'VARCHAR',
                'constraint' => 10,
                'default'    => 'en',
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['template_key', 'version']);
        $this->forge->createTable('notification_templates');

        // ----------------------------------------------------------------
        // notification_attempts (delivery log; PII note above)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'outbox_event_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'template_key' => [
                // NULL when the event was skipped before template resolution
                'type'       => 'VARCHAR',
                'constraint' => 191,
                'null'       => true,
            ],
            'channel' => [
                // 'email' for the MVP (VARCHAR keeps the seam open)
                'type'       => 'VARCHAR',
                'constraint' => 20,
                'default'    => 'email',
            ],
            'recipient' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'status' => [
                // sent|failed|skipped (AttemptStatus enum)
                'type'       => 'VARCHAR',
                'constraint' => 20,
            ],
            'provider_status' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'null'       => true,
            ],
            'error' => [
                'type'       => 'VARCHAR',
                'constraint' => 500,
                'null'       => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('outbox_event_id');
        $this->forge->addKey('status');
        $this->forge->addForeignKey('outbox_event_id', 'outbox_events', 'id', 'RESTRICT');
        $this->forge->createTable('notification_attempts');
    }

    public function down(): void
    {
        // Reverse order: attempts reference outbox_events (RESTRICT).
        $this->forge->dropTable('notification_attempts', true);
        $this->forge->dropTable('notification_templates', true);
        $this->forge->dropTable('outbox_events', true);
    }
}
