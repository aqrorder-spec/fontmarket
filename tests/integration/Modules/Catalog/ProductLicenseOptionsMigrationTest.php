<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Catalog;

use CodeIgniter\Database\Exceptions\DatabaseException;
use Modules\Catalog\Database\Migrations\CreateCatalogTables;
use Modules\Catalog\Database\Migrations\CreateProductLicenseOptions;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\TestCase;

/**
 * License part 2 migration coverage (CAT-006; PLAN.md §3 step 5):
 * product_license_options — owned by the Catalog module, FK to products
 * (Catalog) and license_templates (License part 1, staged first so the
 * SQLite lane can enforce the pairing).
 *
 * @covers CAT-006
 */
final class ProductLicenseOptionsMigrationTest extends TestCase
{
    private ?CreateProductLicenseOptions $migration = null;

    protected function setUp(): void
    {
        parent::setUp();

        CatalogTestDatabase::ensureUsersTable();
        CatalogTestDatabase::ensureLicenseTemplates();

        if (! \Tests\Support\Table::exists('categories')) {
            (new CreateCatalogTables())->up();
        }

        $this->migration = new CreateProductLicenseOptions();

        // Guarded: the once-migration may already have created these tables.
        if (! \Tests\Support\Table::exists('product_license_options')) {
            $this->migration->up();
        }
    }

    protected function tearDown(): void
    {
        // Rows only — NEVER down()/DROP: a dropped table strands every later
        // lane on the shared schema ("no such table" cascade, the exact
        // failure mode the 2026-12-19 audit removed everywhere else).
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testTableIsCreatedWithExpectedColumns(): void
    {
        self::assertTrue(\Tests\Support\Table::exists('product_license_options'));

        $names = array_map(
            static fn (object $field): string => $field->name,
            db()->getFieldData('product_license_options'),
        );

        $expected = [
            'id',
            'product_id',
            'license_template_id',
            'price_override',
            'is_default',
            'is_active',
            'created_at',
            'updated_at',
        ];

        $this->assertEqualsCanonicalizing($expected, $names);
    }

    public function testNewOptionIsActiveAndNotDefault(): void
    {
        CatalogTestDatabase::stage([7]);
        $familyId  = CatalogTestDatabase::family('Defaults Family');
        $productId = CatalogTestDatabase::product(7, $familyId, 'option-defaults');
        $templateId = CatalogTestDatabase::licenseTemplate(21);

        db()->table('product_license_options')->insert([
            'product_id'         => $productId,
            'license_template_id' => $templateId,
            'created_at'         => '2026-12-18 10:00:00',
            'updated_at'         => '2026-12-18 10:00:00',
        ]);

        $row = db()->table('product_license_options')
            ->where('product_id', $productId)
            ->get()
            ->getRowArray();

        self::assertSame('1', (string) $row['is_active']);
        self::assertSame('0', (string) $row['is_default']);
        self::assertNull($row['price_override'], 'price_override is NULL-able minor units.');
    }

    public function testOneRowPerProductTemplatePairing(): void
    {
        CatalogTestDatabase::stage([7]);
        $familyId   = CatalogTestDatabase::family('Pairing Family');
        $productId  = CatalogTestDatabase::product(7, $familyId, 'pairing-product');
        $templateId = CatalogTestDatabase::licenseTemplate(21);

        db()->table('product_license_options')->insert([
            'product_id'         => $productId,
            'license_template_id' => $templateId,
            'created_at'         => '2026-12-18 10:00:00',
            'updated_at'         => '2026-12-18 10:00:00',
        ]);

        $violated = false;

        try {
            db()->table('product_license_options')->insert([
                'product_id'         => $productId,
                'license_template_id' => $templateId,
                'price_override'      => 4900,
                'created_at'         => '2026-12-18 10:00:00',
                'updated_at'         => '2026-12-18 10:00:00',
            ]);
        } catch (DatabaseException) {
            $violated = true;
        }

        self::assertTrue($violated, 'A (product, license template) pairing is unique.');
    }

    public function testPriceOverrideStoresIntegerMinorUnits(): void
    {
        CatalogTestDatabase::stage([7]);
        $familyId   = CatalogTestDatabase::family('Override Family');
        $productId  = CatalogTestDatabase::product(7, $familyId, 'override-product');
        $templateId = CatalogTestDatabase::licenseTemplate(21);

        db()->table('product_license_options')->insert([
            'product_id'         => $productId,
            'license_template_id' => $templateId,
            'price_override'      => 4900,
            'is_default'          => 1,
            'created_at'         => '2026-12-18 10:00:00',
            'updated_at'         => '2026-12-18 10:00:00',
        ]);

        $row = db()->table('product_license_options')
            ->where('product_id', $productId)
            ->get()
            ->getRowArray();

        // ADR-0010: integer minor units only (49.00 stored as 4900).
        self::assertSame('4900', (string) $row['price_override']);
        self::assertSame('1', (string) $row['is_default']);
    }
}
