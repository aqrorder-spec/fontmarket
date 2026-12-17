<?php

declare(strict_types=1);

namespace Modules\Creator\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Creator module schema (CRT-001..CRT-005; PRD §10.1 table list).
 *
 * One migration, four tables (PLAN.md §3 migration order step 2):
 *   creator_applications  — applicant, status, submitted_at, reviewer, decision history (CRT-001)
 *   creator_profiles     — user -> creator identity link, UNIQUE per user (PRD §8.2 "Onboarding")
 *   creator_stores       — store profile, UNIQUE slug + UNIQUE user_id (CRT-002)
 *   creator_payout_profiles — payout identity, sensitive columns encrypted at rest (CRT-005)
 *
 * Conventions (CONVENTIONS.md + PRD §10.6): BIGINT unsigned PKs, FKs to
 * users.id (Shield), utf8mb4 inherited from the connection charset/collation
 * (Config\Database::$default — CI4 MySQLi Forge appends DEFAULT CHARACTER
 * SET utf8mb4 / COLLATE utf8mb4_unicode_ci automatically; no table-level
 * attribute is passed because that would emit SQLite-invalid DDL in the
 * tests group), status as plain VARCHAR (MySQL 8.4 CHECK support exists
 * but the schema stays CHECK-free per task baseline; validation lives in
 * TransitionGuard), created_at/updated_at DATETIME, indexes mirror the
 * real queries (user_id), (status, decided_at), (slug).
 *
 * Column lists follow the PRD requirement acceptance criteria where given;
 * PRD-silent columns are marked "TBD (PRD silent)".
 *
 * @covers CRT-001 CRT-002 CRT-003 CRT-004 CRT-005
 */
final class CreateCreatorTables extends Migration
{
    public function up(): void
    {
        // ----------------------------------------------------------------
        // creator_applications (CRT-001; PRD silent beyond the acceptance
        // criteria list — extra submission fields TBD (PRD silent))
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'user_id' => [
                'type'     => 'BIGINT',
                'constraint' => 20,
                'unsigned' => true,
            ],
            'display_name' => [
                // Requested creator/foundry name — TBD (PRD silent)
                'type'       => 'VARCHAR',
                'constraint' => 120,
            ],
            'portfolio_url' => [
                // Optional supporting link — TBD (PRD silent)
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ],
            'motivation' => [
                // Optional free-text application note — TBD (PRD silent)
                'type' => 'TEXT',
                'null' => true,
            ],
            'status' => [
                // Application machine: submitted/under_review/approved/rejected/suspended
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'default'    => 'submitted',
            ],
            'submitted_at' => [
                'type' => 'DATETIME',
            ],
            'decided_by' => [
                // Reviewer (users.id) — decision history per CRT-001
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'decided_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'decision_note' => [
                // Reviewer note — decision history per CRT-001/CRT-003
                'type' => 'TEXT',
                'null' => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('user_id');
        $this->forge->addKey(['status', 'decided_at']);
        // FK: application.user_id -> users.id (RESTRICT default: decision
        // history is never silently erased; PRD §10.6).
        $this->forge->addForeignKey('user_id', 'users', 'id');
        // A user may hold several application ROWS over time (re-application
        // after rejection preserves history); no UNIQUE on user_id — TBD (PRD silent).
        $this->forge->createTable('creator_applications');

        // ----------------------------------------------------------------
        // creator_profiles (PRD §8.2/§10.1; one identity row per creator)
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
            'display_name' => [
                // Creator display name copied from the approved application — TBD (PRD silent)
                'type'       => 'VARCHAR',
                'constraint' => 120,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('user_id');
        $this->forge->addForeignKey('user_id', 'users', 'id');
        $this->forge->createTable('creator_profiles');

        // ----------------------------------------------------------------
        // creator_stores (CRT-002)
        // ----------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'user_id' => [
                // Ownership anchor chosen over creator_profile_id (PRD silent;
                // user_id is the IDOR check anchor, CRT-004) — one store per creator.
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
            ],
            'slug' => [
                // ASCII lowercase/dashes; unique across the table (CRT-002)
                'type'       => 'VARCHAR',
                'constraint' => 120,
            ],
            'display_name' => [
                'type'       => 'VARCHAR',
                'constraint' => 120,
            ],
            'tagline' => [
                // Short public tagline — TBD (PRD silent)
                'type'       => 'VARCHAR',
                'constraint' => 160,
                'null'       => true,
            ],
            'bio' => [
                // Public store description — TBD (PRD silent)
                'type' => 'TEXT',
                'null' => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('user_id');
        $this->forge->addUniqueKey('slug');
        $this->forge->addForeignKey('user_id', 'users', 'id');
        // NOTE: no status column — public visibility follows the application
        // approval/policy (CRT-002 acceptance), resolved in the read query.
        $this->forge->createTable('creator_stores');

        // ----------------------------------------------------------------
        // creator_payout_profiles (CRT-005; PRD §10.1 "minimalkan data
        // sensitif; gunakan token/reference provider bila tersedia")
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
            'payout_method' => [
                // Generic channel label; provider values TBD (DEC-011/DEC-006)
                'type'       => 'VARCHAR',
                'constraint' => 64,
            ],
            'account_holder_enc' => [
                // Encrypted at rest (CI4 Encryption, env key) — CRT-005
                'type' => 'TEXT',
            ],
            'account_number_enc' => [
                // Encrypted at rest (CI4 Encryption, env key) — CRT-005
                'type' => 'TEXT',
            ],
            'routing_code_enc' => [
                // Encrypted provider routing code — TBD (DEC-011)
                'type' => 'TEXT',
                'null' => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('user_id');
        $this->forge->addForeignKey('user_id', 'users', 'id');
        $this->forge->createTable('creator_payout_profiles');
    }

    public function down(): void
    {
        // Reverse order: payout -> store -> profile -> application.
        $this->forge->dropTable('creator_payout_profiles', true);
        $this->forge->dropTable('creator_stores', true);
        $this->forge->dropTable('creator_profiles', true);
        $this->forge->dropTable('creator_applications', true);
    }
}
