<?php

declare(strict_types=1);

namespace Modules\Asset\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Asset module schema (STR-001..STR-007; PRD §10.2 table list).
 *
 * One migration, five tables (PLAN.md §3 migration order step 6, fixed
 * timestamp 2026-12-18-0300 so products (0200) exists before the
 * product_assets FK; assets referenced by License part 2? no — product
 * maps live in Catalog's 0200; this module only depends on users (Shield)
 * and products (Catalog)):
 *   assets                — owner + final visibility class + kind + current-version pointer
 *   asset_versions        — immutable version rows: server object key, checksum,
 *                           size, content type, storage bucket, encryption, status
 *   asset_upload_sessions — full upload machine driver: staging key, declared
 *                           facts, outcome, expiry (STR-005 TTL groundwork)
 *   asset_scan_results   — inspection evidence (STR-006 readiness precondition)
 *   product_assets        — product/asset/version pin links (STR-007)
 *
 * Conventions (CONVENTIONS.md + PRD §10.6): BIGINT unsigned PKs, FKs as
 * `<singular>_id`, utf8mb4 via the connection charset (MySQLi Forge emits
 * DEFAULT CHARACTER SET utf8mb4 / COLLATE utf8mb4_unicode_ci; no
 * table-level attribute so the SQLite test lane stays valid), statuses
 * plain VARCHAR (machine validation lives in TransitionGuard — schema
 * stays CHECK-free per task baseline), DATETIME timestamps.
 *
 * Column notes:
 *   - object_key carries the SERVER-minted "<root>/<opaque>.<ext>" key
 *     (STR-002); UNIQUE — a key is written once (STR-007).
 *   - asset_versions.object_key of a PRE-READY version points at the
 *     quarantine-staging root; the promotion rewrites it to the final
 *     root. Keys are frozen from `ready` onward. NEEDS_REVIEW: the PRD is
 *     silent on quarantine-key mechanics; re-keying at promotion keeps
 *     final keys minted from content-validated facts.
 *   - assets.current_version_id has NO FK (circular dependency with
 *     asset_versions) — an application-enforced denormalized pointer.
 *   - asset_scan_results has created_at + scanned_at only (immutable
 *     evidence rows; no updated_at).
 *   - product_assets UNIQUE (product_id, asset_id, role): one row per
 *     product/asset/role — PRD-silent on multi-role attach policy
 *     (NEEDS_REVIEW).
 *   - original_filename on sessions is DISPLAY METADATA ONLY (STR-002:
 *     never part of any object key).
 *
 * @covers STR-001 STR-002 STR-004 STR-005 STR-006 STR-007
 */
final class CreateAssetTables extends Migration
{
    public function up(): void
    {
        // ----------------------------------------------------------------
        // assets (PRD §6.8 pemisahan asset; §10.2)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'user_id' => [
                // Owner creator (users.id) — IDOR check anchor.
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'asset_class' => [
                // Final visibility class only: public | private-master |
                // derived (quarantine-staging never lands on an asset row).
                'type'       => 'VARCHAR',
                'constraint' => 32,
            ],
            'kind' => [
                // PRD §6.8 purpose vocabulary (font-file, cover, ...).
                'type'       => 'VARCHAR',
                'constraint' => 64,
            ],
            'current_version_id' => [
                // Promoted (ready) version pointer — app-enforced (no FK:
                // circular with asset_versions.asset_id).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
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
        $this->forge->addKey('user_id');
        $this->forge->addKey('asset_class');
        $this->forge->addForeignKey('user_id', 'users', 'id');
        $this->forge->createTable('assets');

        // ----------------------------------------------------------------
        // asset_versions (STR-007 immutable versioning; PRD §12.1 storage
        // coordinates: bucket, object key, content type, checksum, size,
        // encryption metadata, version)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'asset_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'version_no' => [
                // Sequential per asset (1..n) — updates APPEND rows.
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
            ],
            'object_key' => [
                // Server-minted "<root>/<opaque>.<ext>" (STR-002); written
                // once (STR-007) — pre-ready rows carry the quarantine key.
                'type'       => 'VARCHAR',
                'constraint' => 255,
            ],
            'status' => [
                // Upload machine subset reachable on a version row
                // (uploaded..ready | rejected | failed).
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'default'    => 'uploaded',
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
                'constraint' => 191,
                'null'       => true,
            ],
            'storage_bucket' => [
                // Adapter/bucket label (PRD §12.1: bucket in DB) — 'local'
                // for the dev adapter; secrets NEVER stored here.
                'type'       => 'VARCHAR',
                'constraint' => 191,
                'default'    => 'local',
            ],
            'encryption' => [
                // Encryption-at-rest metadata label (PRD §12.1); null = none.
                'type'       => 'VARCHAR',
                'constraint' => 64,
                'null'       => true,
            ],
            'uploaded_by' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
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
        $this->forge->addUniqueKey('object_key');
        $this->forge->addUniqueKey(['asset_id', 'version_no']);
        $this->forge->addKey('status');
        // RESTRICT default: version history is never silently erased
        // (STR-007 — past transactions reference these keys).
        $this->forge->addForeignKey('asset_id', 'assets', 'id');
        $this->forge->addForeignKey('uploaded_by', 'users', 'id');
        $this->forge->createTable('asset_versions');

        // ----------------------------------------------------------------
        // asset_upload_sessions (upload machine driver; STR-002/STR-003/
        // STR-005)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'user_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'asset_id' => [
                // Target asset for the update flow (null until first
                // completion creates/finds the asset row).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'asset_class' => [
                // Intended FINAL class (public/private-master/derived).
                'type'       => 'VARCHAR',
                'constraint' => 32,
            ],
            'kind' => [
                'type'       => 'VARCHAR',
                'constraint' => 64,
            ],
            'staging_key' => [
                // Server-minted quarantine-staging key (STR-002).
                'type'       => 'VARCHAR',
                'constraint' => 255,
            ],
            'declared_size_bytes' => [
                // Client-declared facts for the transport gate (STR-004).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'declared_checksum' => [
                'type'       => 'CHAR',
                'constraint' => 64,
                'null'       => true,
            ],
            'original_filename' => [
                // DISPLAY METADATA ONLY — never part of any object key
                // (STR-002 acceptance).
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ],
            'product_id' => [
                // Optional declared product intent (products.id, Catalog).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'status' => [
                // Full machine: initiated..ready | failed | rejected.
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'default'    => 'initiated',
            ],
            'outcome_reason' => [
                // Why a terminal fail state was reached (recorded).
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ],
            'asset_version_id' => [
                // The produced version row (set at `uploaded`).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'expires_at' => [
                // Session TTL (STR-005 incomplete-upload cleanup anchor).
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
        $this->forge->addUniqueKey('staging_key');
        $this->forge->addKey('user_id');
        $this->forge->addKey('status');
        $this->forge->addKey('expires_at');
        $this->forge->addForeignKey('user_id', 'users', 'id');
        $this->forge->addForeignKey('asset_id', 'assets', 'id');
        $this->forge->addForeignKey('product_id', 'products', 'id');
        $this->forge->createTable('asset_upload_sessions');

        // ----------------------------------------------------------------
        // asset_scan_results (STR-006 inspection evidence)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'asset_version_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'scanner' => [
                // Scanner implementation identifier ('noop', 'clamav', ...).
                'type'       => 'VARCHAR',
                'constraint' => 64,
            ],
            'verdict' => [
                // passed | rejected.
                'type'       => 'VARCHAR',
                'constraint' => 32,
            ],
            'findings' => [
                // Human-readable summary — NO secrets/tokens/keys (PRD §6.12).
                'type' => 'TEXT',
                'null' => true,
            ],
            'scanned_at' => [
                'type' => 'DATETIME',
            ],
            'created_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('asset_version_id');
        $this->forge->addForeignKey('asset_version_id', 'asset_versions', 'id');
        $this->forge->createTable('asset_scan_results');

        // ----------------------------------------------------------------
        // product_assets (PRD §10.2; FK -> products, assets, asset_versions)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'product_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'asset_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'asset_version_id' => [
                // EXACT version pin (STR-007: new uploads never mutate links).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'role' => [
                // cover | preview | master | ... (role vocabulary PRD-silent).
                'type'       => 'VARCHAR',
                'constraint' => 64,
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
        $this->forge->addUniqueKey(['product_id', 'asset_id', 'role']);
        $this->forge->addKey('asset_id');
        $this->forge->addKey('asset_version_id');
        $this->forge->addForeignKey('product_id', 'products', 'id');
        $this->forge->addForeignKey('asset_id', 'assets', 'id');
        $this->forge->addForeignKey('asset_version_id', 'asset_versions', 'id');
        $this->forge->createTable('product_assets');
    }

    public function down(): void
    {
        // Reverse order: links -> scan evidence -> sessions -> versions -> assets.
        $this->forge->dropTable('product_assets', true);
        $this->forge->dropTable('asset_scan_results', true);
        $this->forge->dropTable('asset_upload_sessions', true);
        $this->forge->dropTable('asset_versions', true);
        $this->forge->dropTable('assets', true);
    }
}
