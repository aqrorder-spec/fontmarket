<?php

declare(strict_types=1);

namespace Modules\Settings\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Marketplace operating-mode persistence (MOM-02 — SSOT §6.2, four tables).
 *
 * Adapted to this repository's conventions per the SSOT §6.1 rule
 * ("adapt names, ID types, FK conventions, and migration style to the
 * actual repository"), with every deviation deliberate:
 *
 *   - `scope_key` VARCHAR NOT NULL DEFAULT 'GLOBAL' replaces the SSOT's
 *     nullable `scope_id` — the §6.2 engine-parity note itself: nullable
 *     scope uniqueness diverges across MySQL/MariaDB; a deterministic
 *     non-null discriminator does not. UNIQUE (marketplace_key,
 *     scope_type, scope_key) keeps one active configuration per scope.
 *   - JSON columns are TEXT (the repo's proven portable representation —
 *     license_snapshots.terms_snapshot precedent), validated at the
 *     application boundary by the publisher/resolver, never trusted raw.
 *   - Actor columns (`created_by`/`approved_by`/`updated_by`/
 *     `requested_by`/`executed_by`) are INT NULL with NO FK: this
 *     migration SEEDS the initial configuration before any user row
 *     exists, and follows the audit_logs.actor_id FK-less actor posture.
 *     They carry Shield user ids when present.
 *   - No `marketplace_policy_versions` (SSOT: conditional — only if
 *     policy rules need an independent lifecycle; none does today).
 *
 * The initial configuration v1 (MULTI_VENDOR, registry defaults) is seeded
 * IN this migration as an immutable frozen snapshot: the platform's
 * enforced reality today is multi-vendor (creators own products;
 * moderation/commission/payouts all live), so this seed changes ZERO
 * behavior — the owner's initial-mode verdict stays OPEN in the Phase 2
 * decision packet; a future SINGLE_VENDOR posture is a MOM-05/06
 * transition through the owner approval chain, never a direct update.
 *
 * Tables (all additive; BIGINT unsigned PKs; FKs RESTRICT to the
 * marketplace_settings row per the repo's no-CASCADE posture; UTC
 * DATETIMEs):
 *   marketplace_settings             — the active-configuration pointer;
 *   marketplace_setting_versions     — immutable published snapshots;
 *   marketplace_capability_overrides — approved overrides (registry
 *                                      defaults may only be turned OFF,
 *                                      never on against the mode);
 *   marketplace_mode_transitions     — the transition state machine's
 *                                      durable record (commands land in
 *                                      MOM-05/06 batches; the table now).
 *
 * @covers MOM-02
 */
final class CreateMarketplaceOperatingModeTables extends Migration
{
    public function up(): void
    {
        // ── marketplace_settings — one active configuration per scope ──
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'marketplace_key' => [
                // Marketplace identity (single global store today).
                'type'       => 'VARCHAR',
                'constraint' => 80,
            ],
            'scope_type' => [
                // Scope discriminator family (GLOBAL only today).
                'type'       => 'VARCHAR',
                'constraint' => 24,
                'default'    => 'GLOBAL',
            ],
            'scope_key' => [
                // Deterministic non-null scope key (replaces the SSOT's
                // nullable scope_id — see class docblock).
                'type'       => 'VARCHAR',
                'constraint' => 80,
                'default'    => 'GLOBAL',
            ],
            'operating_mode' => [
                // OperatingMode enum value (domain-validated; no CHECK
                // per the repo baseline).
                'type'       => 'VARCHAR',
                'constraint' => 24,
            ],
            'active_config_version' => [
                // marketplace_setting_versions.version_number of the
                // active snapshot.
                'type'     => 'BIGINT',
                'constraint' => 20,
                'unsigned' => true,
            ],
            'status' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
                'default'    => 'ACTIVE',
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
        $this->forge->addUniqueKey(['marketplace_key', 'scope_type', 'scope_key']);
        $this->forge->addKey(['operating_mode', 'status']);
        $this->forge->createTable('marketplace_settings', true);

        // ── marketplace_setting_versions — immutable published snapshots ──
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'marketplace_setting_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'version_number' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'operating_mode' => [
                'type'       => 'VARCHAR',
                'constraint' => 24,
            ],
            'config_payload' => [
                // Portable JSON (TEXT) — validated at the application
                // boundary by the publisher/resolver.
                'type' => 'TEXT',
                'null' => false,
            ],
            'registry_version' => [
                // The code-defined registry schema version the snapshot
                // was validated against.
                'type'       => 'VARCHAR',
                'constraint' => 40,
            ],
            'status' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
            ],
            'change_reason' => [
                'type'       => 'VARCHAR',
                'constraint' => 500,
                'null'       => true,
            ],
            'created_by' => [
                // Shield user id when an actor exists; NULL for the
                // system-seeded v1 (see class docblock).
                'type' => 'INT',
                'null' => true,
            ],
            'approved_by' => [
                'type' => 'INT',
                'null' => true,
            ],
            'published_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['marketplace_setting_id', 'version_number']);
        $this->forge->addKey(['marketplace_setting_id', 'status', 'version_number']);
        $this->forge->addForeignKey('marketplace_setting_id', 'marketplace_settings', 'id');
        $this->forge->createTable('marketplace_setting_versions', true);

        // ── marketplace_capability_overrides — approved overrides ──
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'marketplace_setting_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'capability_key' => [
                // MUST reference a registered key (validated at the
                // application boundary; the registry is code-defined).
                'type'       => 'VARCHAR',
                'constraint' => 100,
            ],
            'enabled' => [
                'type'     => 'TINYINT',
                'constraint' => 1,
                'unsigned' => true,
                'default'  => 0,
            ],
            'reason' => [
                // The approved why (maker-checker record).
                'type'       => 'VARCHAR',
                'constraint' => 500,
            ],
            'config_version' => [
                // The version the override was approved against.
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'updated_by' => [
                'type' => 'INT',
                'null' => true,
            ],
            'updated_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['marketplace_setting_id', 'capability_key']);
        $this->forge->addKey(['capability_key', 'enabled']);
        $this->forge->addForeignKey('marketplace_setting_id', 'marketplace_settings', 'id');
        $this->forge->createTable('marketplace_capability_overrides', true);

        // ── marketplace_mode_transitions — durable state-machine record ──
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'marketplace_setting_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'from_mode' => [
                'type'       => 'VARCHAR',
                'constraint' => 24,
            ],
            'to_mode' => [
                'type'       => 'VARCHAR',
                'constraint' => 24,
            ],
            'status' => [
                'type'       => 'VARCHAR',
                'constraint' => 24,
            ],
            'preflight_result' => [
                // Portable JSON (TEXT) — the preflight gate's verdict.
                'type' => 'TEXT',
                'null' => true,
            ],
            'impact_summary' => [
                // Portable JSON (TEXT) — what the transition will affect.
                'type' => 'TEXT',
                'null' => true,
            ],
            'requested_by' => [
                'type' => 'INT',
                'null' => true,
            ],
            'approved_by' => [
                'type' => 'INT',
                'null' => true,
            ],
            'executed_by' => [
                'type' => 'INT',
                'null' => true,
            ],
            'idempotency_key' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
            ],
            'failure_code' => [
                'type'       => 'VARCHAR',
                'constraint' => 80,
                'null'       => true,
            ],
            'failure_detail' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'requested_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'approved_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'started_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'completed_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('idempotency_key');
        $this->forge->addKey(['marketplace_setting_id', 'status', 'requested_at']);
        $this->forge->addForeignKey('marketplace_setting_id', 'marketplace_settings', 'id');
        $this->forge->createTable('marketplace_mode_transitions', true);

        // ── The initial configuration v1 (see class docblock) ──
        $now = gmdate('Y-m-d H:i:s');

        $this->db->table('marketplace_settings')->insert([
            'id'                    => 1,
            'marketplace_key'       => 'fontmarket',
            'scope_type'             => 'GLOBAL',
            'scope_key'              => 'GLOBAL',
            'operating_mode'         => 'MULTI_VENDOR',
            'active_config_version'  => 1,
            'status'                 => 'ACTIVE',
            'created_at'             => $now,
            'updated_at'             => $now,
        ]);

        // The frozen v1 snapshot (validated against the code-defined
        // registry — MOM-01): MULTI_VENDOR + registry defaults, i.e. the
        // platform's enforced reality. Immutable after publication.
        $this->db->table('marketplace_setting_versions')->insert([
            'id'                       => 1,
            'marketplace_setting_id'   => 1,
            'version_number'           => 1,
            'operating_mode'           => 'MULTI_VENDOR',
            'config_payload'           => json_encode([
                // Canonical snapshot shape v1 (the publisher writes the
                // same shape): mode + registry version + the registry
                // DEFAULTS frozen at publication + the override set
                // (empty — v1 is pure mode defaults).
                'operating_mode'   => 'MULTI_VENDOR',
                'registry_version' => '1.0',
                'defaults'         => [
                    'seller_management'         => true,
                    'seller_onboarding'         => true,
                    'seller_product_submission' => true,
                    'seller_product_approval'   => true,
                    'commission_management'    => true,
                    'seller_payout'             => true,
                    'refund_management'         => true,
                ],
                'overrides'        => [],
            ], JSON_THROW_ON_ERROR),
            'registry_version' => '1.0',
            'status'           => 'PUBLISHED',
            'change_reason'    => 'Initial seeded configuration (MOM-02): mirrors the enforced multi-vendor reality; the owner initial-mode verdict stays OPEN in the Phase 2 decision packet.',
            'created_by'      => null,
            'approved_by'     => null,
            'published_at'    => $now,
            'created_at'      => $now,
        ]);
    }

    public function down(): void
    {
        // Children first (all RESTRICT-FK'd to marketplace_settings).
        $this->forge->dropTable('marketplace_mode_transitions', false, true);
        $this->forge->dropTable('marketplace_capability_overrides', false, true);
        $this->forge->dropTable('marketplace_setting_versions', false, true);
        $this->forge->dropTable('marketplace_settings', false, true);
    }
}
