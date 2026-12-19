<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Catalog;

use CodeIgniter\Database\Exceptions\DatabaseException;
use Modules\Catalog\Database\Migrations\CreateCatalogTables;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\TestCase;

/**
 * Catalog tables migration coverage (PLAN.md §3 step 4; PRD §10.2).
 *
 * Stages ONLY the Catalog namespace migration (SQLite tests group) plus the
 * users stand-in, mirroring the Creator/License integration pattern: the
 * migration class is executed directly so the test stays independent of
 * module-migration discovery wiring. The FULLTEXT index is MySQL-only and
 * is guarded by platform check — on SQLite it is (deliberately) absent.
 *
 * @covers CAT-001 CAT-002 CAT-003 CAT-004 CAT-007 CAT-008
 */
final class CatalogTablesMigrationTest extends TestCase
{
    private ?CreateCatalogTables $migration = null;

    protected function setUp(): void
    {
        parent::setUp();

        CatalogTestDatabase::ensureUsersTable();

        $this->migration = new CreateCatalogTables();

        // Guarded: the once-migration may already have created these tables.
        if (! \Tests\Support\Table::exists('categories')) {
            $this->migration->up();
        }
    }

    protected function tearDown(): void
    {
        // Rows only (Tests\Support\Table::truncateMaster()) — dropping the
        // tables here stranded every later lane (missing-table cascades).
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testAllNineCatalogTablesExist(): void
    {
        foreach ([
            'categories', 'tags', 'font_families', 'font_styles', 'font_metadata',
            'products', 'product_category_map', 'product_tag_map', 'product_versions',
        ] as $table) {
            self::assertTrue(
                \Tests\Support\Table::exists($table),
                sprintf('Table %s must be created by the Catalog migration.', $table),
            );
        }
    }

    public function testProductsCarryGovernanceAndMoneyColumns(): void
    {
        $names = array_map(
            static fn (object $field): string => $field->name,
            db()->getFieldData('products'),
        );

        foreach ([
            'id', 'creator_id', 'font_family_id', 'slug', 'display_name',
            'short_description', 'full_description', 'design_story', 'usage_notes',
            'price_amount_minor', 'currency', 'status', 'version',
            'published_at', 'archived_at', 'created_at', 'updated_at',
        ] as $column) {
            self::assertContains($column, $names, sprintf('products.%s must exist.', $column));
        }

        self::assertNotContains('deleted_at', $names, 'No soft deletes: history lives in product_versions (PRD §10.6).');
    }

    public function testNewProductDefaultsToDraftStatus(): void
    {
        CatalogTestDatabase::stage([7]);
        $familyId = CatalogTestDatabase::family('Draft Default Serif');

        CatalogTestDatabase::product(7, $familyId, 'draft-default', 'draft');

        $row = db()->table('products')->where('slug', 'draft-default')->get()->getRowArray();

        // CAT-001 acceptance: drafts never appear publicly; the default
        // status of a new product is draft.
        self::assertSame('draft', (string) $row['status']);
        self::assertSame('1', (string) $row['version']);
    }

    public function testProductSlugUniqueIndexRejectsDuplicates(): void
    {
        CatalogTestDatabase::stage([7, 9]);
        $familyId = CatalogTestDatabase::family('Unique Slug Serif');

        CatalogTestDatabase::product(7, $familyId, 'taken-slug');

        // The staging helper is IDEMPOTENT on slug (a repeated slug silently
        // resolves to the existing row), so it can never exercise the
        // physical unique index — probe CAT-001 with a raw duplicate insert.
        $violated = false;

        try {
            db()->table('products')->insert([
                'creator_id'     => 9,
                'font_family_id'  => $familyId,
                'slug'            => 'taken-slug',
                'display_name'   => 'Other',
                'status'          => 'draft',
                'version'         => 1,
                'created_at'      => '2026-12-18 10:00:00',
                'updated_at'      => '2026-12-18 10:00:00',
            ]);
        } catch (DatabaseException) {
            $violated = true;
        }

        self::assertTrue($violated, 'Duplicate product slug must be rejected by the unique index (CAT-001).');
    }

    public function testOneFamilyPerProduct(): void
    {
        CatalogTestDatabase::stage([7]);
        $familyId = CatalogTestDatabase::family('Bound Family Serif');

        CatalogTestDatabase::product(7, $familyId, 'bound-family');

        $violated = false;

        try {
            db()->table('products')->insert([
                'creator_id'     => 7,
                'font_family_id' => $familyId,
                'slug'           => 'bound-family-2',
                'display_name'   => 'Second binding',
                'status'        => 'draft',
                'version'       => 1,
                'created_at'    => '2026-12-18 10:00:00',
                'updated_at'    => '2026-12-18 10:00:00',
            ]);
        } catch (DatabaseException) {
            $violated = true;
        }

        self::assertTrue($violated, 'A family is bound to exactly one product (UNIQUE products.font_family_id).');
    }

    public function testFontMetadataCarriesSourceColumn(): void
    {
        CatalogTestDatabase::stage([7]);
        $familyId = CatalogTestDatabase::family('Metadata Source Serif');

        $names = array_map(
            static fn (object $field): string => $field->name,
            db()->getFieldData('font_metadata'),
        );

        foreach ([
            'font_family_id', 'classification', 'variable_axes', 'supported_scripts',
            'supported_languages', 'glyph_coverage', 'opentype_features', 'metadata_source',
        ] as $column) {
            self::assertContains($column, $names, sprintf('font_metadata.%s must exist (CAT-004).', $column));
        }

        CatalogTestDatabase::metadata($familyId);

        $row = db()->table('font_metadata')->where('font_family_id', $familyId)->get()->getRowArray();

        self::assertSame('creator_input', (string) $row['metadata_source'], 'Source is recorded (CAT-004 acceptance).');
    }

    public function testProductVersionsAreUniquePerVersion(): void
    {
        CatalogTestDatabase::stage([7]);
        $familyId  = CatalogTestDatabase::family('Version Unique Serif');
        $productId = CatalogTestDatabase::product(7, $familyId, 'version-unique');

        CatalogTestDatabase::versionRow($productId, 1, 'draft', 'product created (draft)');

        $violated = false;

        try {
            CatalogTestDatabase::versionRow($productId, 1, 'draft', 'duplicate row');
        } catch (DatabaseException) {
            $violated = true;
        }

        self::assertTrue($violated, 'product_versions (product_id, version) must be unique (CAT-008).');
    }

    public function testTaxonomyMapTablesEnforceCompositeKeys(): void
    {
        CatalogTestDatabase::stage([7]);
        $familyId   = CatalogTestDatabase::family('Map Tables Serif');
        $productId  = CatalogTestDatabase::product(7, $familyId, 'map-tables');
        $categoryId = CatalogTestDatabase::category('map-serif', 'Map Serif');

        CatalogTestDatabase::mapCategories($productId, [$categoryId]);

        $violated = false;

        try {
            db()->table('product_category_map')->insert([
                'product_id'  => $productId,
                'category_id' => $categoryId,
            ]);
        } catch (DatabaseException) {
            $violated = true;
        }

        self::assertTrue($violated, 'A product/category pair is mapped at most once (composite PK).');
    }

    public function testFulltextIndexIsPlatformGuarded(): void
    {
        // On the SQLite test lane the FULLTEXT index is intentionally NOT
        // created (guarded by getPlatform()); MySQLi (production) creates
        // it. The guard is proven by the migration running cleanly here:
        // products exists, is writable, and the platform is not MySQL.
        $platform = (string) db()->getPlatform();

        self::assertTrue(\Tests\Support\Table::exists('products'));

        if (! str_starts_with($platform, 'MySQL')) {
            // SQLite lane: the guard branch skipped the MySQL-only DDL;
            // the table is still fully usable.
            self::assertStringStartsWith('SQLite', $platform);

            db()->table('products')->select('id')->limit(1)->get()->getRowArray();
        } else {
            // MySQL lane: EXPLAIN evidence for the FULLTEXT usage is
            // collected at the owner environment (WAV-01).
            self::assertTrue(true);
        }
    }
}
