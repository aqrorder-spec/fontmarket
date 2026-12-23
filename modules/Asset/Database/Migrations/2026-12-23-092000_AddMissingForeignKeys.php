<?php

declare(strict_types=1);

namespace Modules\Asset\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Missing foreign-key anchors (ADR-0028, audit DB-FK-001/002 @ a9d1743c):
 *
 *   asset_upload_sessions.asset_version_id → asset_versions.id
 *     (DB-FK-001): the nullable produced-version pointer was a bare BIGINT
 *     with a plain lookup key — an upload session could point at a version
 *     row that does not exist. The nullable FK restores referential
 *     integrity (NULL while the session is pre-'uploaded', RESTRICT once
 *     set — mirroring every other FK in this schema).
 *
 *   creator_applications.decided_by → users.id
 *     (DB-FK-002): the reviewer pointer was BIGINT(20) while users.id is
 *     INT(11) — MySQL refuses a type-mismatched FK (errno 3780), so the
 *     column is aligned to INT UNSIGNED NULL first on MySQL/MariaDB (the
 *     SQLite test lane skips the type step: SQLite FK enforcement does not
 *     require type matching and both names share INTEGER affinity).
 *
 * Orphan preflight (fail loud by design): rows whose pointers reference
 * missing target rows are a data incident to resolve BEFORE the FK exists,
 * not something to silently clean up inside a migration.
 *
 * Explicit FK names (identical on both drivers) for clean reversible drops.
 *
 * @covers STR-007 (upload session → produced version anchor) + CRT-001
 */
final class AddMissingForeignKeys extends Migration
{

    public function up(): void
    {
        // ----------------------------------------------------------------
        // (1) asset_upload_sessions.asset_version_id → asset_versions.id
        // ----------------------------------------------------------------
        // Raw preflight SQL (prefix-qualified — the builder would not
        // prefix-qualify cross-table conditions written by hand).
        $prefix = $this->db->DBPrefix;

        $orphanUploads = (int) $this->db->query(
            'SELECT COUNT(*) AS n FROM ' . $this->db->escapeIdentifiers($prefix . 'asset_upload_sessions') . ' s'
            . ' LEFT JOIN ' . $this->db->escapeIdentifiers($prefix . 'asset_versions') . ' v ON v.id = s.asset_version_id'
            . ' WHERE s.asset_version_id IS NOT NULL AND v.id IS NULL',
        )->getRowArray()['n'] ?? 0;

        if ($orphanUploads > 0) {
            throw new \RuntimeException(sprintf(
                'Migration AddMissingForeignKeys preflight: %d asset_upload_sessions row(s) reference a missing '
                . 'asset_versions row — resolve the orphan incident before adding the FK.',
                $orphanUploads,
            ));
        }

        // No explicit constraint name: SQLite's Forge refuses custom FK
        // names, and BOTH drivers then use CI4's uniform auto name
        // {DBPrefix}{table}_{column}_foreign — which down() targets.
        $this->forge->addForeignKey(
            'asset_version_id',
            'asset_versions',
            'id',
            '',
            'RESTRICT',
        );
        $this->forge->processIndexes('asset_upload_sessions');

        // ----------------------------------------------------------------
        // (2) creator_applications.decided_by → users.id
        // ----------------------------------------------------------------
        $orphanDeciders = (int) $this->db->query(
            'SELECT COUNT(*) AS n FROM ' . $this->db->escapeIdentifiers($prefix . 'creator_applications') . ' a'
            . ' LEFT JOIN ' . $this->db->escapeIdentifiers($prefix . 'users') . ' u ON u.id = a.decided_by'
            . ' WHERE a.decided_by IS NOT NULL AND u.id IS NULL',
        )->getRowArray()['n'] ?? 0;

        if ($orphanDeciders > 0) {
            throw new \RuntimeException(sprintf(
                'Migration AddMissingForeignKeys preflight: %d creator_applications row(s) carry a decided_by value '
                . 'with no matching users row — resolve the orphan incident before adding the FK.',
                $orphanDeciders,
            ));
        }

        // MySQL/MariaDB require the FK column type to MATCH users.id (INT
        // UNSIGNED); SQLite enforces FKs without type matching (same INTEGER
        // affinity) and its Forge cannot MODIFY columns — skip the type
        // alignment on that lane.
        if ($this->db->DBDriver === 'MySQLi') {
            $this->db->query(
                'ALTER TABLE ' . $this->db->escapeIdentifiers($this->db->DBPrefix . 'creator_applications')
                . ' MODIFY ' . $this->db->escapeIdentifiers('decided_by') . ' INT(11) UNSIGNED NULL',
            );
        }

        $this->forge->addForeignKey(
            'decided_by',
            'users',
            'id',
            '',
            'RESTRICT',
        );
        $this->forge->processIndexes('creator_applications');
    }

    public function down(): void
    {
        // The CI4 auto constraint name on BOTH drivers:
        // {DBPrefix}{table}_{column}_foreign.
        $this->forge->dropForeignKey(
            'creator_applications',
            $this->db->DBPrefix . 'creator_applications_decided_by_foreign',
        );

        if ($this->db->DBDriver === 'MySQLi') {
            // Restore the original (mis-typed) BIGINT shape.
            $this->db->query(
                'ALTER TABLE ' . $this->db->escapeIdentifiers($this->db->DBPrefix . 'creator_applications')
                . ' MODIFY ' . $this->db->escapeIdentifiers('decided_by') . ' BIGINT(20) UNSIGNED NULL',
            );
        }

        $this->forge->dropForeignKey(
            'asset_upload_sessions',
            $this->db->DBPrefix . 'asset_upload_sessions_asset_version_id_foreign',
        );
    }
}
