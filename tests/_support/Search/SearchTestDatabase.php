<?php

declare(strict_types=1);

namespace Tests\Support\Search;

use Tests\Support\Catalog\CatalogTestDatabase;

/**
 * Shared Search feature/integration staging: minimal stand-in tables for
 * the Catalog-owned tables the Search projection reads (products,
 * font_families, font_metadata, categories, product_category_map, tags,
 * product_tag_map, font_styles) plus seeding helpers — the real tables
 * belong to the Catalog module, not this branch (Creator-lane
 * CreatorTestDatabase pattern: stand-in fixtures that document the column
 * assumptions being tested).
 *
 * The stand-in columns mirror EXACTLY the Catalog migration
 * 2026-12-18-020000_CreateCatalogTables.php (reconciled): products carry
 * font_family_id + price_amount_minor; family_name/foundry live in
 * font_families; classification lives in font_metadata (keyed by
 * font_family_id); font_styles are keyed by font_family_id.
 *
 * product() transparently translates the legacy override keys used by the
 * feature tests ('classification', 'foundry', 'family_name',
 * 'amount_minor') into the real per-table columns.
 */
final class SearchTestDatabase
{
    /**
     * Create the stand-in tables (idempotent).
     */
    public static function ensureTables(): void
    {
        $forge = \Config\Database::forge();

        if (! \Tests\Support\Table::exists('products')) {
            $forge->addField([
                'id'                 => ['type' => 'INT', 'constraint' => 9, 'unsigned' => true, 'auto_increment' => true],
                'creator_id'         => ['type' => 'INT', 'constraint' => 9, 'unsigned' => true],
                'font_family_id'     => ['type' => 'INT', 'constraint' => 9, 'unsigned' => true],
                'slug'               => ['type' => 'VARCHAR', 'constraint' => 191],
                'display_name'       => ['type' => 'VARCHAR', 'constraint' => 191],
                'short_description'  => ['type' => 'TEXT'],
                'full_description'   => ['type' => 'TEXT', 'null' => true],
                'status'             => ['type' => 'VARCHAR', 'constraint' => 32],
                'price_amount_minor' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true],
                'currency'           => ['type' => 'VARCHAR', 'constraint' => 3],
                'published_at'       => ['type' => 'DATETIME', 'null' => true],
                'created_at'         => ['type' => 'DATETIME', 'null' => true],
                'updated_at'         => ['type' => 'DATETIME', 'null' => true],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('products', true);
        }

        if (! \Tests\Support\Table::exists('font_families')) {
            $forge->addField([
                'id'          => ['type' => 'INT', 'constraint' => 9, 'unsigned' => true, 'auto_increment' => true],
                'family_name' => ['type' => 'VARCHAR', 'constraint' => 191],
                'foundry'     => ['type' => 'VARCHAR', 'constraint' => 191],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('font_families', true);
        }

        if (! \Tests\Support\Table::exists('font_metadata')) {
            $forge->addField([
                'id'             => ['type' => 'INT', 'constraint' => 9, 'unsigned' => true, 'auto_increment' => true],
                'font_family_id' => ['type' => 'INT', 'constraint' => 9, 'unsigned' => true],
                'classification' => ['type' => 'VARCHAR', 'constraint' => 32, 'null' => true],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('font_metadata', true);
        }

        if (! \Tests\Support\Table::exists('categories')) {
            $forge->addField([
                'id'   => ['type' => 'INT', 'constraint' => 9, 'unsigned' => true, 'auto_increment' => true],
                'slug' => ['type' => 'VARCHAR', 'constraint' => 191],
                'name' => ['type' => 'VARCHAR', 'constraint' => 191],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('categories', true);
        }

        if (! \Tests\Support\Table::exists('product_category_map')) {
            $forge->addField([
                'product_id'  => ['type' => 'INT', 'constraint' => 9, 'unsigned' => true],
                'category_id' => ['type' => 'INT', 'constraint' => 9, 'unsigned' => true],
            ]);
            $forge->createTable('product_category_map', true);
        }

        if (! \Tests\Support\Table::exists('tags')) {
            $forge->addField([
                'id'   => ['type' => 'INT', 'constraint' => 9, 'unsigned' => true, 'auto_increment' => true],
                'slug' => ['type' => 'VARCHAR', 'constraint' => 191],
                'name' => ['type' => 'VARCHAR', 'constraint' => 191],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('tags', true);
        }

        if (! \Tests\Support\Table::exists('product_tag_map')) {
            $forge->addField([
                'product_id' => ['type' => 'INT', 'constraint' => 9, 'unsigned' => true],
                'tag_id'     => ['type' => 'INT', 'constraint' => 9, 'unsigned' => true],
            ]);
            $forge->createTable('product_tag_map', true);
        }

        if (! \Tests\Support\Table::exists('font_styles')) {
            $forge->addField([
                'id'             => ['type' => 'INT', 'constraint' => 9, 'unsigned' => true, 'auto_increment' => true],
                'font_family_id' => ['type' => 'INT', 'constraint' => 9, 'unsigned' => true],
                'style'          => ['type' => 'VARCHAR', 'constraint' => 191],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('font_styles', true);
        }
    }

    /**
     * Clear the staged rows (feature-test teardown). Tables themselves stay:
     * the shared persistent schema owns them; rows are cleared FK-safe via
     * Tests\Support\Table::truncateMaster() (a DDL drop here would abort
     * partway under foreign_keys=ON and strand later lanes without tables).
     */
    public static function dropTables(): void
    {
        \Tests\Support\Table::truncateMaster();
    }

    /**
     * Seed one product row + its family/metadata rows (defaults published;
     * overrides follow the Catalog schema; legacy keys 'classification',
     * 'foundry', 'family_name', 'amount_minor' are translated to their real
     * tables/columns so existing feature seeds keep working).
     *
     * @param array<string, mixed> $overrides
     */
    public static function product(int $id, array $overrides = []): void
    {
        // products.creator_id is FK-bound to Shield users.id — stage the
        // parent row idempotently before the product insert.
        CatalogTestDatabase::stage([1]);

        $familyId = 1000 + $id;

        $familyRow = [
            'id'          => $familyId,
            'family_name' => sprintf('Family %d', $id),
            'foundry'     => 'Foundry One',
            'created_at'  => '2026-12-18 10:00:00',
            'updated_at'  => '2026-12-18 10:00:00',
        ];

        $metadataRow = [
            'id'              => $familyId,
            'font_family_id'  => $familyId,
            'classification'  => $overrides['classification'] ?? 'sans',
            'created_at'      => '2026-12-18 10:00:00',
            'updated_at'      => '2026-12-18 10:00:00',
        ];

        $productRow = [
            'id'                 => $id,
            'creator_id'         => 1,
            'font_family_id'     => $familyId,
            'slug'               => sprintf('font-%d', $id),
            'display_name'       => sprintf('Font %d', $id),
            'short_description'  => sprintf('A staged font family number %d.', $id),
            'full_description'   => sprintf('Full description of the staged font %d.', $id),
            'status'             => 'published',
            'price_amount_minor' => 1900,
            'currency'           => 'USD',
            'published_at'       => sprintf('2026-12-%02d 09:00:00', max(1, min(31, $id))),
            'created_at'         => '2026-12-01 09:00:00',
            'updated_at'         => '2026-12-01 09:00:00',
        ];

        // Legacy override translation (feature tests use these keys).
        if (array_key_exists('classification', $overrides)) {
            $metadataRow['classification'] = $overrides['classification'];
            unset($overrides['classification']);
        }

        if (array_key_exists('family_name', $overrides)) {
            $familyRow['family_name'] = $overrides['family_name'];
            unset($overrides['family_name']);
        }

        if (array_key_exists('foundry', $overrides)) {
            $familyRow['foundry'] = $overrides['foundry'];
            unset($overrides['foundry']);
        }

        if (array_key_exists('amount_minor', $overrides)) {
            $productRow['price_amount_minor'] = $overrides['amount_minor'];
            unset($overrides['amount_minor']);
        }

        db()->table('font_families')->insert($familyRow);
        db()->table('font_metadata')->insert($metadataRow);
        db()->table('products')->insert(array_merge($productRow, $overrides));
    }

    public static function category(int $id, string $slug): void
    {
        db()->table('categories')->insert([
            'id'         => $id,
            'slug'       => $slug,
            'name'       => $slug,
            'is_active'  => 1,
            'created_at' => '2026-12-18 10:00:00',
            'updated_at' => '2026-12-18 10:00:00',
        ]);
    }

    public static function tag(int $id, string $slug): void
    {
        db()->table('tags')->insert([
            'id'         => $id,
            'slug'       => $slug,
            'name'       => $slug,
            'is_active'  => 1,
            'created_at' => '2026-12-18 10:00:00',
            'updated_at' => '2026-12-18 10:00:00',
        ]);
    }

    public static function mapCategory(int $productId, int $categoryId): void
    {
        db()->table('product_category_map')->insert([
            'product_id'  => $productId,
            'category_id' => $categoryId,
        ]);
    }

    public static function mapTag(int $productId, int $tagId): void
    {
        db()->table('product_tag_map')->insert([
            'product_id' => $productId,
            'tag_id'     => $tagId,
        ]);
    }

    /**
     * Seed one font style row (keyed by font_family_id — the real Catalog
     * schema; family ids created by product() are 1000 + product id).
     * name + timestamps are NOT NULL on the real Catalog table — supply them.
     */
    public static function style(int $id, int $fontFamilyId, string $style): void
    {
        db()->table('font_styles')->insert([
            'id'             => $id,
            'font_family_id' => $fontFamilyId,
            'name'           => $style,
            'style'          => $style,
            'created_at'     => '2026-12-18 10:00:00',
            'updated_at'     => '2026-12-18 10:00:00',
        ]);
    }
}
