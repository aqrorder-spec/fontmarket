<?php

declare(strict_types=1);

namespace Modules\Admin\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Admin module schema (PRD §6.14 ADM; REA-MAP §3 module 17; ADR-0012).
 *
 * audit_logs is APPEND-ONLY (PRD invariant 13): no updated_at column, no
 * update/delete repository methods, no soft deletes. Rows are written by
 * DatabaseAuditWriter through the SHARED db() connection so the insert
 * joins (and rolls back with) the caller's open business transaction
 * (invariant 15 analogue; mirrors outbox_events / DatabaseOutbox).
 *
 * Conventions mirror the Catalog migration: BIGINT unsigned PK, plain
 * VARCHAR machine values, DATETIME stamps, no table attributes (keeps the
 * SQLite test lane portable).
 *
 * @covers ADM (audit trail table)
 */
final class CreateAuditLogs extends Migration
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
            'occurred_at' => [
                // When the audited action happened (writer clock), not the
                // physical insert time.
                'type' => 'DATETIME',
            ],
            'actor_id' => [
                // Acting user (users.id); NULL for guest/system actions.
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'actor_groups' => [
                // JSON list of the actor's groups at action time — the role
                // context that makes privilege-abuse audits reviewable.
                'type' => 'TEXT',
                'null' => true,
            ],
            'action' => [
                // Machine name, e.g. 'settings.updated' (domain.event).
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'target_type' => [
                // Entity kind of the target, e.g. 'user', 'settings'.
                'type'       => 'VARCHAR',
                'constraint' => 64,
            ],
            'target_id' => [
                // int or opaque id, stringified (mixed id kinds → VARCHAR).
                'type'       => 'VARCHAR',
                'constraint' => 64,
                'null'       => true,
            ],
            'context' => [
                // Scrubbed JSON (AdminRules::CONTEXT_SCRUB_PATTERN); may be
                // a truncated prefix when oversized (AdminRules::MAX_CONTEXT_BYTES).
                'type' => 'TEXT',
                'null' => true,
            ],
            'correlation_id' => [
                // Request correlation id for cross-cutting tracing.
                'type'       => 'VARCHAR',
                'constraint' => 64,
                'null'       => true,
            ],
            'created_at' => [
                // Physical insert time. Deliberately NO updated_at:
                // append-only (invariant 13).
                'type' => 'DATETIME',
            ],
        ]);

        $this->forge->addPrimaryKey('id');

        // Reader access paths (audit viewer filters + summaries).
        $this->forge->addKey('actor_id');
        $this->forge->addKey('action');
        $this->forge->addKey(['target_type', 'target_id']);
        $this->forge->addKey('occurred_at');

        $this->forge->createTable('audit_logs');
    }

    public function down(): void
    {
        // Schema rollback only; the runtime contract offers no row deletion.
        $this->forge->dropTable('audit_logs', true);
    }
}
