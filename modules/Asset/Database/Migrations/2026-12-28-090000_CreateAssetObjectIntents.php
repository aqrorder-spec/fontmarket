<?php

declare(strict_types=1);

namespace Modules\Asset\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * asset_object_intents (S3-M12 — the orphan-crash-window ledger):
 *
 * ONE row per (intent_kind, object_key) — the unique key; record() is the
 * idempotent entry written BEFORE the object-storage operation that can
 * orphan (the sealed promotion copy target 'sealed-final', the preview
 * derivative target 'preview-derivative'). The reconciler drives the
 * state machine pending -> referenced | cleanup_pending -> done | dead.
 *
 * PK/FK AUDIT (user-mandated):
 *   - PK: id BIGINT UNSIGNED AUTO_INCREMENT — the repository floor
 *     convention (every migration table's PK posture).
 *   - FK: ZERO foreign keys BY DESIGN — the M09 ledger posture,
 *     verbatim: intent evidence must OUTLIVE the rows it references.
 *     expected_version_id is deliberately NOT an FK (a version row
 *     deleted while its orphan intent is still pending must never
 *     cascade-delete the pending reconciliation work) — informational
 *     reference only.
 *   - attempts/next_attempt_at: the work-order minimum schema's retry
 *     fields; the ACTIVE retry machinery stays the M09
 *     asset_cleanup_jobs ledger's.
 *   - last_error: redacted + truncated storage failure message — no
 *     URLs/secrets (PRD §6.12 / AST-DC-07).
 *
 * @covers S3-M12
 */
final class CreateAssetObjectIntents extends Migration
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
            'intent_kind' => [
                // 'sealed-final' | 'preview-derivative' (extensible evidence vocabulary).
                'type'       => 'VARCHAR',
                'constraint' => 32,
            ],
            'object_key' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
            ],
            'expected_version_id' => [
                // Informational parent reference — deliberately NOT an FK
                // (see the class docblock's PK/FK audit).
                'type' => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'state' => [
                // pending | referenced | cleanup_pending | done | dead.
                'type'       => 'VARCHAR',
                'constraint' => 32,
            ],
            'attempts' => [
                // The reserved retry field (the ACTIVE retry lives in asset_cleanup_jobs).
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
            ],
            'last_error' => [
                // Truncated, redacted — no URLs/secrets.
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ],
            'next_attempt_at' => [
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
        $this->forge->addUniqueKey(['intent_kind', 'object_key']);
        $this->forge->addKey('state');
        $this->forge->addKey('next_attempt_at');
        $this->forge->createTable('asset_object_intents');
    }

    public function down(): void
    {
        $this->forge->dropTable('asset_object_intents', true);
    }
}
