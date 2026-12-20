<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Catalog;

use Modules\Catalog\Database\Migrations\CreateCollections;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\TestCase;

/**
 * Collections tables migration coverage (CAT-009; PRD §10.2).
 *
 * Stages the catalog base first (collection_products carries FKs to
 * products), then runs the collections migration directly — mirroring
 * the CatalogTablesMigrationTest lane pattern.
 *
 * @covers CAT-009
 */
final class CollectionsMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        CatalogTestDatabase::ensureUsersTable();

        if (! \Tests\Support\Table::exists('categories')) {
            (new \Modules\Catalog\Database\Migrations\CreateCatalogTables())->up();
        }

        CatalogTestDatabase::ensureCollections();
    }

    protected function tearDown(): void
    {
        // Rows only (Tests\Support\Table::truncateMaster()).
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testBothCollectionsTablesExist(): void
    {
        foreach (['collections', 'collection_products'] as $table) {
            self::assertTrue(
                \Tests\Support\Table::exists($table),
                sprintf('Table %s must be created by the collections migration.', $table),
            );
        }
    }

    public function testCollectionProductsCarriesBothForeignKeys(): void
    {
        $driver = db()->DBDriver;
        $table  = db()->DBPrefix . 'collection_products';

        if ($driver === 'SQLite3') {
            $prefix = db()->DBPrefix;

            // PRAGMA foreign_key_list reports the PREFIXED referenced
            // table names — strip so the assertion is prefix-independent.
            $fks = array_map(
                static function (array $row) use ($prefix): string {
                    $ref = (string) ($row['table'] ?? '');

                    return $prefix !== '' && str_starts_with($ref, $prefix) ? substr($ref, strlen($prefix)) : $ref;
                },
                db()->query('PRAGMA foreign_key_list("' . $table . '")')->getResultArray(),
            );

            self::assertContains('collections', $fks, 'collection_products must FK-reference collections.');
            self::assertContains('products', $fks, 'collection_products must FK-reference products.');

            return;
        }

        if ($driver === 'MySQLi') {
            $prefix = db()->DBPrefix;
            $rows   = db()->query(
                "SELECT REFERENCED_TABLE_NAME AS referenced FROM information_schema.KEY_COLUMN_USAGE
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = '" . $table . "'
                   AND REFERENCED_TABLE_NAME IS NOT NULL",
            )->getResultArray();

            // Strip the prefix so the assertion is prefix-independent.
            $referenced = array_map(
                static function (array $row) use ($prefix): string {
                    $ref = (string) $row['referenced'];

                    return $prefix !== '' && str_starts_with($ref, $prefix) ? substr($ref, strlen($prefix)) : $ref;
                },
                $rows,
            );

            self::assertContains('collections', $referenced);
            self::assertContains('products', $referenced);

            return;
        }

        self::fail(sprintf('Unsupported driver %s for the FK assertion.', $driver));
    }

    public function testUniqueConstraintsHold(): void
    {
        $collectionId = CatalogTestDatabase::collection('mig-unique', 'Migration Unique');
        $familyId     = CatalogTestDatabase::family('Migration Unique Family');
        $productId    = CatalogTestDatabase::product(7, $familyId, 'mig-unique-product');

        CatalogTestDatabase::attachToCollection($collectionId, $productId, 1);

        // The (collection, product) pair is unique.
        try {
            CatalogTestDatabase::attachToCollection($collectionId, $productId, 2);
            self::fail('Attaching the same product twice must violate the unique constraint.');
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException) {
            $mapRows = db()->table('collection_products')->where('collection_id', $collectionId)->countAllResults();
            self::assertSame(1, $mapRows, 'The rejected duplicate insert left exactly the original map row.');
        }

        // The collection slug is unique.
        try {
            db()->table('collections')->insert([
                'slug'       => 'mig-unique',
                'title'      => 'Duplicate slug',
                'is_visible' => 1,
                'created_at' => '2026-12-20 10:00:00',
                'updated_at' => '2026-12-20 10:00:00',
            ]);
            self::fail('A duplicate collection slug must violate the unique constraint.');
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException) {
            $slugRows = db()->table('collections')->where('slug', 'mig-unique')->countAllResults();
            self::assertSame(1, $slugRows, 'The rejected duplicate slug insert left exactly the original row.');
        }
    }
}
