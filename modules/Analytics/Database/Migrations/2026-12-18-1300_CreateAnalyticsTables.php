<?php

declare(strict_types=1);

namespace Modules\Analytics\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Analytics module schema (ANA-003; PRD §10.2 table list / §6.12).
 *
 * One append-only table: analytics_events.
 *
 * Conventions (mirrors the Catalog/Creator migrations): BIGINT unsigned
 * PK; utf8mb4 inherited from the connection charset (no table
 * attributes, so the SQLite test lane stays portable); DATETIME
 * timestamps; NO updated_at — rows are immutable facts, updates are
 * forbidden and retention prune deletes whole rows only.
 *
 * payload is JSON in TEXT, PII-free by discipline: the recorder strips
 * keys matching /email|password|token|secret|url/i BEFORE persisting and
 * callers pass pseudonymous context only (ids, counters, slugs) — PRD
 * §6.12 rows are pseudonymous by design.
 *
 * Index plan: (event_name, occurred_at) for per-name windowed counts,
 * occurred_at for the retention prune scan, actor_id for top-actor
 * aggregates.
 *
 * PRD-silent columns are marked "TBD (PRD silent)" in place.
 *
 * @covers ANA-003
 */
final class CreateAnalyticsTables extends Migration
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
            // PRD §6.12 analytics event name (NAME_MAP translation or
            // passthrough default — see Config\AnalyticsRules).
            'event_name' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            // Emitting module (prefix-derived; NULL when unknown).
            'source_module' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'null'       => true,
            ],
            'occurred_at' => [
                'type' => 'DATETIME',
            ],
            'actor_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            // Common\Log\CorrelationId::current() captured at record
            // time (the kernel DomainEvent base has no correlation field).
            'correlation_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 64,
                'null'       => true,
            ],
            // Scrubbed JSON context (write-side redaction discipline).
            'payload' => [
                'type' => 'TEXT',
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
        ]);

        $this->forge->addPrimaryKey('id');
        $this->forge->addKey(['event_name', 'occurred_at']);
        $this->forge->addKey('occurred_at');
        $this->forge->addKey('actor_id');

        // ifNotExists: the SQLite test lane calls up() repeatedly from
        // setUp() (dropTable in down() is equally guarded).
        $this->forge->createTable('analytics_events', true);
    }

    public function down(): void
    {
        $this->forge->dropTable('analytics_events', true);
    }
}
