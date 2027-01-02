<?php

declare(strict_types=1);

namespace Modules\Content\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Content module schema (D05-BUILD-01, 2027-01-02; the discovery §8's
 * first table, bounded by the batch plan).
 *
 * ONE table: articles — the SSOT's CNT-001/CNT-002 controls live on it:
 *   slug        VARCHAR(191) UNIQUE — the CNT-001 unique-slug rule
 *   sanitized_html MEDIUMTEXT — the sanitizer's OUTPUT (raw input never
 *                 persists; the strict whitelist runs at WRITE)
 *   status      VARCHAR 'draft'|'published'|'unpublished' (PHP-enum
 *               validated, schema CHECK-free per baseline)
 *   published_at DATETIME NULL — the deterministic CNT-001 publish gate:
 *               visibility resolves as status='published' AND
 *               published_at <= NOW() (a future date = a deterministic
 *               scheduled publish, the SSOT gate's own wording)
 *   seo_meta    TEXT NULL (JSON: title/description only — the SEO
 *               surface beyond meta is DEC-021, staged)
 *   author_id   INT FK → users.id (RESTRICT) — the row's authorship
 *               identity; editorial role separation is DEC-021, staged
 *
 * NOT built (staged behind DEC-021, recorded in the plan): the
 * article_revisions review workflow and the article_media_refs embed
 * allowlist — no dead schema for undecided policy.
 *
 * PK/FK audit (the standing mandate): ONE table added (80 → 81, the
 * 21st standalone module root); ONE FK added (102 → 103, RESTRICT — no
 * ON DELETE CASCADE anywhere); ONE unique index; no PK, no FK, no table
 * elsewhere touched. The schema contract rides v8 → v9; the migrations
 * gate's OWN table manifest gains the 81st entry (Lesson 76's third pin
 * surface).
 *
 * @covers CNT-001 CNT-002
 */
final class CreateContentTables extends Migration
{
    public function up(): void
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'slug' => [
                // CNT-001: unique slug — [a-z0-9-]{1,191} validated at the
                // command, anchored in the database.
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'title' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
            'sanitized_html' => [
                // The sanitizer's OUTPUT (the whitelist runs at WRITE).
                'type' => 'MEDIUMTEXT',
            ],
            'status' => [
                // draft|published|unpublished (ArticleStatus enum).
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'default'    => 'draft',
            ],
            'published_at' => [
                // The deterministic publish gate (CNT-001): visibility is
                // status='published' AND published_at <= NOW().
                'type'  => 'DATETIME',
                'null'  => true,
            ],
            'seo_meta' => [
                // JSON {title?, description?} — the meta surface only.
                'type'  => 'TEXT',
                'null'  => true,
            ],
            'author_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
            ],
            'updated_at' => [
                'type' => 'DATETIME',
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('slug');
        $this->forge->addKey(['status', 'published_at']);
        $this->forge->addForeignKey('author_id', 'users', 'id');
        $this->forge->createTable('articles');
    }

    public function down(): void
    {
        $this->forge->dropTable('articles', true);
    }
}
