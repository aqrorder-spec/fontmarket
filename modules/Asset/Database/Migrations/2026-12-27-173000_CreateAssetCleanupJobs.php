<?php

declare(strict_types=1);

namespace Modules\Asset\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * asset_cleanup_jobs (S3-M09 / AST-S3-07 — the durable retry ledger):
 *
 * ONE row per (job_kind, object_key) — the unique key; the enqueue is
 * idempotent, every state transition reuses the same row (bounded
 * exponential backoff, the terminal dead state).
 *
 * Deliberately NO foreign keys: cleanup evidence must outlive the rows
 * it references (deleting a version must never cascade-delete the
 * pending cleanup work for its bytes) — the ledger is self-contained.
 *
 * @covers S3-M09 (AST-S3-07)
 */
final class CreateAssetCleanupJobs extends Migration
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
            'job_kind' => [
                // 'object-delete' (the vocabulary is extensible evidence).
                'type'       => 'VARCHAR',
                'constraint' => 32,
            ],
            'object_key' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
            ],
            'status' => [
                // pending | done | dead.
                'type'       => 'VARCHAR',
                'constraint' => 32,
            ],
            'attempts' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
            ],
            'last_error' => [
                // Truncated storage failure message — NO URLs/secrets (PRD §6.12).
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ],
            'next_attempt_at' => [
                // The bounded exponential backoff window (null when done/dead).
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
        $this->forge->addUniqueKey(['job_kind', 'object_key']);
        $this->forge->addKey('status');
        $this->forge->addKey('next_attempt_at');
        $this->forge->createTable('asset_cleanup_jobs');
    }

    public function down(): void
    {
        $this->forge->dropTable('asset_cleanup_jobs', true);
    }
}
