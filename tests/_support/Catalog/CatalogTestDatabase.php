<?php

declare(strict_types=1);

namespace Tests\Support\Catalog;

use Modules\Catalog\Database\Migrations\CreateCatalogTables;
use Modules\Catalog\Database\Migrations\CreateCollections;
use Modules\Catalog\Database\Migrations\CreateProductLicenseOptions;
use Modules\License\Database\Migrations\CreateLicenseTemplates;

/**
 * Shared Catalog feature/integration staging helpers:
 *   - minimal `users` stand-in (Shield owns the real users migrations),
 *   - license_templates stand-in (License part 1 table, needed by the
 *     product_license_options FK in the SQLite test lane),
 *   - fixture rows for the catalog tables.
 */
final class CatalogTestDatabase
{
    /**
     * @param list<int> $userIds users to stage (idempotent)
     */
    public static function stage(array $userIds): void
    {
        self::ensureUsersTable();
        self::ensureLicenseTemplates();

        foreach ($userIds as $id) {
            $existing = db()->table('users')->select('id')->where('id', $id)->limit(1)->get()->getRowArray();

            if ($existing !== null) {
                continue;
            }

            db()->table('users')->insert([
                'id'    => $id,
                'email' => sprintf('user-%d@example.test', $id),
            ]);
        }
    }

    /**
     * Minimal users stand-in (Shield owns the real users migrations).
     */
    public static function ensureUsersTable(): void
    {
        if (\Tests\Support\Table::exists('users')) {
            return;
        }

        $forge = \Config\Database::forge();
        $forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'email' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
            ],
        ]);
        $forge->addPrimaryKey('id');
        $forge->createTable('users', true);
    }

    /**
     * license_templates stand-in via the License part 1 migration class
     * (needed for the product_license_options FK before SQLite allows
     * inserts referencing it).
     */
    public static function ensureLicenseTemplates(): void
    {
        if (\Tests\Support\Table::exists('license_templates')) {
            return;
        }

        (new CreateLicenseTemplates())->up();
    }

    /**
     * Stage the License part 2 table (run after catalog tables exist).
     */
    public static function ensureProductLicenseOptions(): void
    {
        if (\Tests\Support\Table::exists('product_license_options')) {
            return;
        }

        (new CreateProductLicenseOptions())->up();
    }

    /**
     * Full catalog staging (users + license_templates + catalog tables +
     * product_license_options) for lanes that do not use DatabaseTestTrait.
     *
     * Idempotent: stageAll() runs per test method (setUp) inside one shared
     * connection, so every migration call MUST be guarded — an unguarded
     * (new CreateCatalogTables())->up() re-ran CREATE TABLE on every setUp
     * and exploded with "table `db_categories` already exists" (62x in the
     * 2026-12-18 CI audit).
     */
    public static function stageAll(array $userIds): void
    {
        self::ensureUsersTable();
        self::ensureLicenseTemplates();

        if (! \Tests\Support\Table::exists('categories')) {
            (new CreateCatalogTables())->up();
        }

        self::ensureProductLicenseOptions();

        self::stage($userIds);
    }

    /**
     * Tear down the full staging (reverse dependency order).
     *
     * Shared persistent schema: rows only, FK-safe order — tables are never
     * dropped mid-suite (see Tests\Support\Table::truncateMaster()).
     */
    public static function regressAll(): void
    {
        \Tests\Support\Table::truncateMaster();
    }

    /**
     * Idempotent license template fixture (unique name/slug per id).
     *
     * @param array<string, mixed> $overrides
     */
    public static function licenseTemplate(int $id, array $overrides = []): int
    {
        $existing = db()->table('license_templates')->select('id')->where('id', $id)->limit(1)->get()->getRowArray();

        if ($existing !== null) {
            return $id;
        }

        $row = array_merge([
            'id'         => $id,
            'name'       => sprintf('License %d', $id),
            'slug'       => sprintf('license-%d', $id),
            'is_active'  => 1,
        ], $overrides);

        db()->table('license_templates')->insert($row);

        return $id;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    public static function family(string $familyName = 'Interstate Serif', array $overrides = []): int
    {
        // Idempotent: the shared persistent schema accumulates fixture rows
        // across tests, so a repeated family name must resolve to the
        // existing row instead of tripping the unique name constraint.
        $existing = db()->table('font_families')->select('id')->where('family_name', $familyName)->limit(1)->get()->getRowArray();

        if ($existing !== null) {
            return (int) $existing['id'];
        }

        $row = array_merge([
            'family_name' => $familyName,
            'foundry'     => 'Ghost Foundry',
            'created_at'  => '2026-12-18 10:00:00',
            'updated_at'  => '2026-12-18 10:00:00',
        ], $overrides);

        db()->table('font_families')->insert($row);

        return (int) db()->table('font_families')->select('id')->where('family_name', $familyName)->orderBy('id', 'DESC')->limit(1)->get()->getRowArray()['id'];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    public static function product(int $creatorId, int $familyId, string $slug, string $status = 'draft', array $overrides = []): int
    {
        // Idempotent (slug is unique): the shared persistent schema keeps
        // rows across tests, so a repeated slug resolves to the existing row.
        $existing = db()->table('products')->select('id')->where('slug', $slug)->limit(1)->get()->getRowArray();

        if ($existing !== null) {
            return (int) $existing['id'];
        }

        // products.creator_id is FK-bound to Shield users — callers pass
        // fixture ids that their own lane may never have staged (the lane
        // logging in a REAL Shield user does not create row 7/9/…).
        self::stage([$creatorId]);

        $row = array_merge([
            'creator_id'     => $creatorId,
            'font_family_id' => $familyId,
            'slug'           => $slug,
            'display_name'   => sprintf('%s Display', $slug),
            'status'        => $status,
            'version'       => 1,
            'created_at'    => '2026-12-18 10:00:00',
            'updated_at'    => '2026-12-18 10:00:00',
        ], $overrides);

        db()->table('products')->insert($row);

        return (int) db()->table('products')->select('id')->where('slug', $slug)->limit(1)->get()->getRowArray()['id'];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    public static function style(int $familyId, string $name, int $sortOrder, array $overrides = []): int
    {
        $row = array_merge([
            'font_family_id' => $familyId,
            'name'            => $name,
            'sort_order'      => $sortOrder,
            'created_at'      => '2026-12-18 10:00:00',
            'updated_at'      => '2026-12-18 10:00:00',
        ], $overrides);

        db()->table('font_styles')->insert($row);

        return (int) db()->table('font_styles')->select('id')->where('font_family_id', $familyId)->orderBy('id', 'DESC')->limit(1)->get()->getRowArray()['id'];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    public static function metadata(int $familyId, array $overrides = []): int
    {
        $row = array_merge([
            'font_family_id'     => $familyId,
            'classification'     => 'sans',
            'metadata_source'    => 'creator_input',
            'created_at'         => '2026-12-18 10:00:00',
            'updated_at'         => '2026-12-18 10:00:00',
        ], $overrides);

        db()->table('font_metadata')->insert($row);

        return (int) db()->table('font_metadata')->select('id')->where('font_family_id', $familyId)->limit(1)->get()->getRowArray()['id'];
    }

    /**
     * Idempotent category fixture (unique slug).
     */
    public static function category(string $slug, string $name, bool $isActive = true): int
    {
        $existing = db()->table('categories')->select('id')->where('slug', $slug)->limit(1)->get()->getRowArray();

        if ($existing !== null) {
            return (int) $existing['id'];
        }

        db()->table('categories')->insert([
            'slug'       => $slug,
            'name'       => $name,
            'is_active'  => $isActive ? 1 : 0,
            'created_at' => '2026-12-18 10:00:00',
            'updated_at' => '2026-12-18 10:00:00',
        ]);

        return (int) db()->table('categories')->select('id')->where('slug', $slug)->limit(1)->get()->getRowArray()['id'];
    }

    /**
     * Idempotent tag fixture (unique slug).
     */
    public static function tag(string $slug, string $name, bool $isActive = true): int
    {
        $existing = db()->table('tags')->select('id')->where('slug', $slug)->limit(1)->get()->getRowArray();

        if ($existing !== null) {
            return (int) $existing['id'];
        }

        db()->table('tags')->insert([
            'slug'       => $slug,
            'name'       => $name,
            'is_active'  => $isActive ? 1 : 0,
            'created_at' => '2026-12-18 10:00:00',
            'updated_at' => '2026-12-18 10:00:00',
        ]);

        return (int) db()->table('tags')->select('id')->where('slug', $slug)->limit(1)->get()->getRowArray()['id'];
    }

    /**
     * @param list<int> $categoryIds
     */
    public static function mapCategories(int $productId, array $categoryIds): void
    {
        foreach ($categoryIds as $categoryId) {
            db()->table('product_category_map')->insert([
                'product_id'  => $productId,
                'category_id' => $categoryId,
            ]);
        }
    }

    /**
     * @param list<int> $tagIds
     */
    public static function mapTags(int $productId, array $tagIds): void
    {
        foreach ($tagIds as $tagId) {
            db()->table('product_tag_map')->insert([
                'product_id' => $productId,
                'tag_id'     => $tagId,
            ]);
        }
    }

    /**
     * Stage the CAT-009 collections tables (guarded; catalog tables must
     * already exist — collection_products carries FKs to both).
     */
    public static function ensureCollections(): void
    {
        if (! \Tests\Support\Table::exists('collections')) {
            (new CreateCollections())->up();
        }
    }

    /**
     * Idempotent collection fixture (unique slug).
     *
     * @param array<string, mixed> $overrides
     */
    public static function collection(string $slug, string $title, bool $isVisible = true, array $overrides = []): int
    {
        $existing = db()->table('collections')->select('id')->where('slug', $slug)->limit(1)->get()->getRowArray();

        if ($existing !== null) {
            return (int) $existing['id'];
        }

        $row = array_merge([
            'slug'        => $slug,
            'title'       => $title,
            'is_visible'  => $isVisible ? 1 : 0,
            'created_at'  => '2026-12-20 10:00:00',
            'updated_at'  => '2026-12-20 10:00:00',
        ], $overrides);

        db()->table('collections')->insert($row);

        return (int) db()->table('collections')->select('id')->where('slug', $slug)->limit(1)->get()->getRowArray()['id'];
    }

    /**
     * Attach a product to a collection at the given curation position
     * (unique pair — repeated calls must use distinct products).
     */
    public static function attachToCollection(int $collectionId, int $productId, int $sortOrder = 1): void
    {
        db()->table('collection_products')->insert([
            'collection_id' => $collectionId,
            'product_id'    => $productId,
            'sort_order'    => $sortOrder,
            'created_at'    => '2026-12-20 10:00:00',
            'updated_at'    => '2026-12-20 10:00:00',
        ]);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    public static function versionRow(int $productId, int $version, string $status, string $summary, array $overrides = []): int
    {
        $row = array_merge([
            'product_id'     => $productId,
            'version'        => $version,
            'status'         => $status,
            'snapshot'       => '{}',
            'change_summary' => $summary,
            'created_at'     => '2026-12-18 10:00:00',
        ], $overrides);

        db()->table('product_versions')->insert($row);

        return (int) db()->table('product_versions')->select('id')->where('product_id', $productId)->where('version', $version)->limit(1)->get()->getRowArray()['id'];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    public static function licenseOption(int $productId, int $templateId, array $overrides = []): int
    {
        $row = array_merge([
            'product_id'         => $productId,
            'license_template_id' => $templateId,
            'price_override'      => null,
            'is_default'          => 0,
            'is_active'           => 1,
            'created_at'          => '2026-12-18 10:00:00',
            'updated_at'          => '2026-12-18 10:00:00',
        ], $overrides);

        db()->table('product_license_options')->insert($row);

        return (int) db()->table('product_license_options')->select('id')->where('product_id', $productId)->where('license_template_id', $templateId)->limit(1)->get()->getRowArray()['id'];
    }
}
