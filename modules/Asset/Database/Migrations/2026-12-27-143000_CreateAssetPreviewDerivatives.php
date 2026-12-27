<?php

declare(strict_types=1);

namespace Modules\Asset\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * asset_preview_derivatives (S3-M06 / AST-S3-09 — the WOFF2 preview
 * derivative ledger):
 *
 * The parent linkage is a type-matched non-null BIGINT UNSIGNED FK to
 * asset_versions.id with the house RESTRICT posture (mirroring every
 * other FK in this schema; a derivative row cannot outlive its master
 * version — deleting a version requires clearing its derivatives
 * first, which the version lifecycle does not do: rows are evidence).
 *
 * UNIQUE (asset_version_id, kind): exactly ONE derivative row per
 * version per kind — idempotent regeneration reuses the same row (the
 * unavailable -> generated recovery), never a duplicate row or a
 * second object.
 *
 * The object_key is nullable: unavailable/disabled rows carry no
 * object. The key, when present, lives under the derived/ root —
 * never private-master/ (the master stays private).
 *
 * @covers S3-M06 (AST-S3-09)
 */
final class CreateAssetPreviewDerivatives extends Migration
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
            'asset_version_id' => [
                // Parent linkage (STR-007: the derivative pins the exact version).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'kind' => [
                // Derivative vocabulary ('woff2-subset' — PRD-silent, NEEDS_REVIEW).
                'type'       => 'VARCHAR',
                'constraint' => 32,
            ],
            'status' => [
                // generated | unavailable | disabled.
                'type'       => 'VARCHAR',
                'constraint' => 32,
            ],
            'object_key' => [
                // The derived/ root key — null while unavailable/disabled.
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ],
            'checksum_sha256' => [
                'type'       => 'CHAR',
                'constraint' => 64,
                'null'       => true,
            ],
            'size_bytes' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'content_type' => [
                'type'       => 'VARCHAR',
                'constraint' => 128,
                'null'       => true,
            ],
            'reason' => [
                // The unavailability/disabled explanation — NO secrets (PRD §6.12).
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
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
        $this->forge->addUniqueKey(['asset_version_id', 'kind']);
        $this->forge->addKey('status');
        $this->forge->addForeignKey('asset_version_id', 'asset_versions', 'id');
        $this->forge->createTable('asset_preview_derivatives');
    }

    public function down(): void
    {
        $this->forge->dropTable('asset_preview_derivatives', true);
    }
}
