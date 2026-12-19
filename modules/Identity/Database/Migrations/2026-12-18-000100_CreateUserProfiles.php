<?php

declare(strict_types=1);

namespace Modules\Identity\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Identity-owned `user_profiles` table (PRD §10.1; migration order slot
 * 2026-12-18-0001 per docs/PLAN.md §3 — runs before Creator/Catalog FKs).
 *
 * Column set note: PRD §10.1 lists `user_profiles` as a logical entity but
 * is SILENT on its columns. The persisted columns below are the verified
 * minimum for the account/profile surface (PRD §4.1) and are marked
 * `TBD (PRD silent)` individually — nothing beyond that is invented.
 *
 * Charset: utf8mb4 comes from the connection defaults (Config\Database:
 * charset utf8mb4 / utf8mb4_unicode_ci — ADR-0002) which the MySQLi Forge
 * appends to CREATE TABLE automatically; per-table attributes are
 * deliberately NOT passed so the same migration runs on the SQLite test
 * driver (Config\Database::$tests) unchanged.
 */
final class CreateUserProfiles extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            // Owning Shield user (users.id) — UNIQUE: one profile per user.
            // @todo NEEDS_REVIEW (ADR-0014): Shield 1.2's users.id column type
            //   MUST match Shield users.id exactly (int(11) unsigned) —
            //   MySQL rejects FK column pairs with mismatched types; SQLite
            //   does not compare them, so only the MySQL migrate step sees it.
            'user_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
            ],
            // TBD (PRD silent §10.1): display name for the profile surface.
            'display_name' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'null'       => true,
            ],
            // Timestamps managed by UserProfileModel ($useTimestamps).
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
        $this->forge->addUniqueKey('user_id');
        // Profile rows die with their user (PRD §10.1 users ↔ user_profiles 1:1).
        $this->forge->addForeignKey('user_id', 'users', 'id', '', 'CASCADE');

        $this->forge->createTable('user_profiles');
    }

    public function down(): void
    {
        $this->forge->dropTable('user_profiles', true);
    }
}
