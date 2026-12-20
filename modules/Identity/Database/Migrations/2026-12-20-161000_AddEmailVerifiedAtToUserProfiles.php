<?php

declare(strict_types=1);

namespace Modules\Identity\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Adds `user_profiles.email_verified_at` (AUTH-002 email-verification
 * state): NULL until the user consumes a valid email_verify token; the
 * timestamp records WHEN the address was verified (a boolean cannot).
 *
 * Deliberate scope note (PRD-silent, recorded): login is NOT gated on
 * verification for the MVP — the column is informational state for the
 * account surface; the owner may tighten it at the install gate.
 */
final class AddEmailVerifiedAtToUserProfiles extends Migration
{
    public function up(): void
    {
        $this->forge->addColumn('user_profiles', [
            'email_verified_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);
    }

    public function down(): void
    {
        $this->forge->dropColumn('user_profiles', 'email_verified_at');
    }
}
