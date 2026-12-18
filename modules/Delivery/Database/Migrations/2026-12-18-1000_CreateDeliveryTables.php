<?php

declare(strict_types=1);

namespace Modules\Delivery\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Delivery module schema (STR-008/STR-009; PRD §10.3 `download_grants` +
 * `download_events`; REA-MAP §4.8): the download-lifecycle persistence
 * owned by the Delivery module.
 *
 * One migration, two tables:
 *   download_grants — one row per issued temporary access (PRD §6.8 step 5):
 *                     entitlement + asset version + buyer + SERVER-HELD
 *                     object key + delivery posture ('presigned'|'proxied')
 *                     + short-TTL expiry + TransitionGuard-guarded status.
 *   download_events — STR-009 minimum data: entitlement, asset version,
 *                     timestamp, result + risk metadata (buyer id +
 *                     correlation id), one row per lifecycle outcome
 *                     (granted|denied|redeemed|expired|revoked|error).
 *
 * Conventions (CONVENTIONS.md + PRD §10.6, mirrors the sibling module
 * migrations): BIGINT unsigned AI PKs; FKs RESTRICT; statuses as plain
 * VARCHAR validated by TransitionGuard (GrantStatus::MAP — the schema stays
 * CHECK-free per baseline); no table attributes so the SQLite test lane
 * stays portable; created_at/updated_at DATETIME.
 *
 * `url` carries the presigned URL for grant audit-shape ONLY (shape parity
 * with the issued temporary access). Hash-hardening — storing a digest
 * instead of the credential — is post-MVP; the column is never logged and
 * never surfaced to views (PRD §6.12 log redaction; a presigned URL is a
 * bearer credential until expiry — see EntitlementQueryInterface).
 *
 * @covers STR-008 STR-009
 */
final class CreateDeliveryTables extends Migration
{
    public function up(): void
    {
        // ----------------------------------------------------------------
        // download_grants (STR-008)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'grant_ref' => [
                // 'DG-' + OpaqueId (22 base62 chars) = 25 chars; public,
                // opaque, unguessable (ADR-0008 refs posture).
                'type'       => 'VARCHAR',
                'constraint' => 32,
            ],
            'entitlement_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'buyer_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'asset_version_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'object_key' => [
                // Server-held storage coordinate (STR-002); never client
                // supplied.
                'type'       => 'VARCHAR',
                'constraint' => 500,
            ],
            'delivery_mode' => [
                // 'presigned' | 'proxied' (PRD §6.8 issuance postures).
                'type'       => 'VARCHAR',
                'constraint' => 20,
            ],
            'url' => [
                // Presigned URL for grant audit-shape only — see class
                // docblock (never logged; hash-hardening post-MVP).
                'type'       => 'VARCHAR',
                'constraint' => 500,
                'null'       => true,
            ],
            'status' => [
                // GrantStatus values; TransitionGuard-driven.
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'default'    => 'issued',
            ],
            'attempts' => [
                // Redemption attempt counter (server-side policy facts).
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
                'default'    => 0,
            ],
            'expires_at' => [
                'type' => 'DATETIME',
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('grant_ref');
        $this->forge->addKey('entitlement_id');
        $this->forge->addKey('buyer_id');
        $this->forge->addKey('asset_version_id');
        $this->forge->addForeignKey('entitlement_id', 'entitlements', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('buyer_id', 'users', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->addForeignKey('asset_version_id', 'asset_versions', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('download_grants');

        // ----------------------------------------------------------------
        // download_events (STR-009 minimum data)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'grant_id' => [
                // Null for denied requests (no grant was ever issued).
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'entitlement_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'buyer_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'asset_version_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'result' => [
                // granted|denied|redeemed|expired|revoked|error.
                'type'       => 'VARCHAR',
                'constraint' => 32,
            ],
            'reason' => [
                // Machine-ish token ('no_entitlement', 'limit_reached', ...).
                'type'       => 'VARCHAR',
                'constraint' => 64,
                'null'       => true,
            ],
            'correlation_id' => [
                // Request correlation flowing into the record (risk metadata).
                'type'       => 'VARCHAR',
                'constraint' => 64,
                'null'       => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('buyer_id');
        $this->forge->addKey('entitlement_id');
        $this->forge->addKey('result');
        $this->forge->addForeignKey('grant_id', 'download_grants', 'id', 'RESTRICT', 'RESTRICT');
        $this->forge->createTable('download_events');
    }

    public function down(): void
    {
        // Reverse dependency order: events reference grants.
        $this->forge->dropTable('download_events', true);
        $this->forge->dropTable('download_grants', true);
    }
}
