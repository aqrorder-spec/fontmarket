<?php

declare(strict_types=1);

namespace Modules\License\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * License part 1 (LIC-001): platform-approved license templates table.
 *
 * Table content policy (DEC-013: license taxonomy TBD):
 *   - NO seed data: the table starts EMPTY. Business license names/terms are
 *     supplied purely by admins (data-driven) after Product Owner + legal
 *     ratification (PRD §6.7 note). This migration creates structure only.
 *
 * Column policy: PRD §10.3 lists `license_templates` WITHOUT a column
 * breakdown. LIC-001 acceptance ("nama, deskripsi, batas penggunaan") +
 * PRD §6.7 example dimensions ("desktop, webfont, app, ePub, server,
 * broadcast, atau jenis lain") drive the shape: neutral identity fields plus
 * nullable INT usage-limit columns named after the PRD's own example list.
 * All limits are NULL-able: NULL = limit not expressed (semantics/units TBD,
 * DEC-013). Price is deliberately absent here — per-product pricing arrives
 * with product_license_options in License part 2 (migration 2026-12-18-0220).
 *
 * Charset: utf8mb4 (utf8mb4_unicode_ci) comes from the connection config
 * (Config\Database::$default) and is applied by the MySQLi Forge on CREATE
 * TABLE automatically; no table attributes are passed so the migration stays
 * portable for the SQLite test lane.
 *
 * No soft deletes: deactivation is the is_active flag; rows are never removed
 * (records preserved — LIC-005 sibling rule).
 *
 * @covers LIC-001
 */
final class CreateLicenseTemplates extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'name' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
                'null'       => false,
            ],
            'slug' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
                'null'       => false,
            ],
            'description' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            // Usage-limit columns (PRD §6.7 example dimensions; DEC-013:
            // units/semantics TBD pending PO ratification; NULL = not set).
            'desktop_limit' => [
                'type'     => 'INT',
                'unsigned' => true,
                'null'     => true,
            ],
            'webfont_limit' => [
                'type'     => 'INT',
                'unsigned' => true,
                'null'     => true,
            ],
            'app_limit' => [
                'type'     => 'INT',
                'unsigned' => true,
                'null'     => true,
            ],
            'epub_limit' => [
                'type'     => 'INT',
                'unsigned' => true,
                'null'     => true,
            ],
            'server_limit' => [
                'type'     => 'INT',
                'unsigned' => true,
                'null'     => true,
            ],
            'broadcast_limit' => [
                'type'     => 'INT',
                'unsigned' => true,
                'null'     => true,
            ],
            'is_active' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'unsigned'   => true,
                'null'       => false,
                'default'   => 1,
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

        $this->forge->addKey('id', true);
        $this->forge->addUniqueKey('name');
        $this->forge->addUniqueKey('slug');

        $this->forge->createTable('license_templates', true);
    }

    public function down(): void
    {
        $this->forge->dropTable('license_templates', true);
    }
}
