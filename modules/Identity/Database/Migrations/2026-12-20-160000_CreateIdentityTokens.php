<?php

declare(strict_types=1);

namespace Modules\Identity\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Identity-owned `identity_tokens` table (AUTH-002: "verifikasi email dan
 * reset password" — the expiring, single-use, hashed token mechanism).
 *
 * One table for both purposes (email_verify | password_reset — the purpose
 * column discriminates): the domain concept is identical (one hashed
 * one-time token per user and purpose; Domain\IdentityTokenPolicy).
 *
 * Storage policy (AUTH-002 acceptance criterion): token_hash holds the
 * SHA-256 hex of the raw token — the raw value exists only inside the
 * delivered email, never at rest in any table (which is also why these
 * emails go through the EmailSenderInterface seam directly, NOT through
 * the transactional outbox: an outbox row would persist the raw token in
 * its payload).
 *
 * Charset: utf8mb4 comes from the connection defaults (ADR-0002); no
 * per-table attributes so the same migration runs on the SQLite test
 * driver unchanged.
 */
final class CreateIdentityTokens extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            // Owning Shield user (users.id) — same INT(11) unsigned shape as
            // CreateUserProfiles (MySQL FK pair-type match).
            'user_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
            ],
            // IdentityTokenPolicy::PURPOSE_* ('email_verify'|'password_reset').
            'purpose' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
            ],
            // SHA-256 hex of the raw token — NEVER the raw value (AUTH-002).
            'token_hash' => [
                'type'       => 'CHAR',
                'constraint' => 64,
            ],
            // Inclusive expiry bound ('Y-m-d H:i:s').
            'expires_at' => [
                'type' => 'DATETIME',
            ],
            // Consumption timestamp; NULL while the token is unused.
            'consumed_at' => [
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
        $this->forge->addUniqueKey('token_hash');
        // At most one PENDING row per (user, purpose) is enforced by the
        // issue path (deletePending + insert); a plain index backs the
        // (user_id, purpose) lookups without over-constraining history.
        $this->forge->addKey(['user_id', 'purpose']);
        $this->forge->addForeignKey('user_id', 'users', 'id', '', 'CASCADE');

        $this->forge->createTable('identity_tokens');
    }

    public function down(): void
    {
        $this->forge->dropTable('identity_tokens', true);
    }
}
