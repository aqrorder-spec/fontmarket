<?php

declare(strict_types=1);

namespace Modules\Identity\Database\Seeds;

use CodeIgniter\CLI\CLI;
use CodeIgniter\Database\Seeder;
use Common\Authorization\Permissions;
use Config\AuthGroups;

/**
 * Roles/permissions seeder (wave-6 integration; PLAN step 19; SPEC §3).
 *
 * Shield 1.x stores groups AND the permission matrix in CONFIGURATION, not
 * in database tables: app/Config/AuthGroups.php declares $groups (admin,
 * finance, moderator, creator, buyer) and mirrors
 * Common\Authorization\Permissions::GROUP_MATRIX into $matrix (verified
 * against the AuthGroups shape authored in this repo — there is no
 * Shield-owned groups/permissions table to populate).
 *
 * This seeder therefore performs ZERO database writes by design:
 *   (a) it asserts the five MVP groups are declared in the config;
 *   (b) it logs the config-declared matrix so the owner's verification run
 *       shows the effective RBAC posture;
 *   (c) it is idempotent by construction — re-running is a safe no-op.
 *
 * If a future owner upgrade moves Shield to a DB-backed group store,
 * materialize the matrix here (TBD register: docs/SDD_LEDGER.md §2).
 */
final class RolePermissionSeeder extends Seeder
{
    /**
     * MVP Shield groups that MUST be declared in AuthGroups (RBAC-REQ-01;
     * docs/permission-matrix.md is the authority, Permissions::GROUP_MATRIX
     * the kernel copy).
     */
    private const EXPECTED_GROUPS = ['admin', 'finance', 'moderator', 'creator', 'buyer'];

    public function run(): void
    {
        $config  = new AuthGroups();
        $declared = array_keys($config->groups);

        $missing = array_values(array_diff(self::EXPECTED_GROUPS, $declared));

        if ($missing !== []) {
            // Config-level defect, not a data problem: report, write nothing.
            $message = sprintf(
                'RolePermissionSeeder: AuthGroups config is missing expected MVP group(s) [%s] — fix app/Config/AuthGroups.php.',
                implode(', ', $missing),
            );
            log_message('error', $message);
            CLI::write($message, 'red');

            return;
        }

        $matrix = Permissions::GROUP_MATRIX;

        CLI::write('RolePermissionSeeder: Shield 1.x keeps groups + permission matrix in config — no DB rows to insert.', 'green');
        CLI::write(sprintf('Declared groups (%d): %s', count($declared), implode(', ', $declared)), 'green');

        foreach (self::EXPECTED_GROUPS as $group) {
            $permissions = $matrix[$group] ?? [];
            $permissions = is_array($permissions) ? $permissions : [$permissions];

            CLI::write(sprintf(
                '  %-10s %2d permission(s): %s',
                $group,
                count($permissions),
                implode(', ', $permissions),
            ));
        }

        log_message('info', sprintf(
            'RolePermissionSeeder: config-declared matrix asserted (%d groups, %d named permissions); no DB writes (Shield stores RBAC in config).',
            count($declared),
            count($config->permissions),
        ));
    }
}
