<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Catalog\Domain\Entities\ProductLicenseOption;
use Modules\Catalog\Infrastructure\Repositories\ProductLicenseOptionRepository;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\TestCase;

/**
 * Product license option repository (CAT-006; License part 2 table owned
 * by Catalog): replace-for-product semantics + active-only reads for the
 * buyer-facing path.
 *
 * @covers CAT-006
 */
final class ProductLicenseOptionRepositoryTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Catalog';

    private ProductLicenseOptionRepository $options;

    protected function setUp(): void
    {
        parent::setUp();

        CatalogTestDatabase::stage([7]);
        CatalogTestDatabase::licenseTemplate(21);
        CatalogTestDatabase::licenseTemplate(22);

        $this->options = new ProductLicenseOptionRepository(
            new \Modules\Catalog\Infrastructure\Models\ProductLicenseOptionsModel(),
        );
    }

    public function testReplaceForProductRewritesTheWholeSet(): void
    {
        [$productId] = $this->stagedProduct('opt-replace');

        // An older row for template 21 exists; the replace must drop it.
        db()->table('product_license_options')->insert([
            'product_id'         => $productId,
            'license_template_id' => 21,
            'price_override'      => 1000,
            'created_at'         => '2026-12-18 10:00:00',
            'updated_at'         => '2026-12-18 10:00:00',
        ]);

        $this->options->replaceForProduct($productId, [
            ProductLicenseOption::draft($productId, 21, 4900, true, true),
            ProductLicenseOption::draft($productId, 22, null, false, true),
        ]);

        $rows = $this->options->listByProduct($productId);

        self::assertCount(2, $rows);
        self::assertSame(21, $rows[0]->licenseTemplateId, 'is_default DESC orders the default first.');
        self::assertSame(4900, $rows[0]->priceOverrideMinor);
        self::assertTrue($rows[0]->isDefault);
        self::assertNull($rows[1]->priceOverrideMinor);
    }

    public function testReplaceWithEmptySetClearsOptions(): void
    {
        [$productId] = $this->stagedProduct('opt-clear');

        CatalogTestDatabase::licenseOption($productId, 21);

        $this->options->replaceForProduct($productId, []);

        self::assertSame(0, db()->table('product_license_options')->where('product_id', $productId)->countAllResults());
    }

    public function testActiveOnlyReadHidesInactiveRows(): void
    {
        [$productId] = $this->stagedProduct('opt-active');

        $activeId   = CatalogTestDatabase::licenseOption($productId, 21, ['is_default' => 1]);
        $inactiveId = CatalogTestDatabase::licenseOption($productId, 22, ['is_active' => 0]);

        $active = $this->options->listByProduct($productId, true);

        self::assertCount(1, $active);
        self::assertSame($activeId, (int) $active[0]->id);

        // Buyer-facing read path never returns inactive options; the row
        // itself stays visible to the creator surface.
        $inactiveRow = $this->options->findByIdForProduct($productId, $inactiveId);

        self::assertNotNull($inactiveRow, 'Row exists for the creator surface.');
        self::assertFalse($inactiveRow->isActive);
        self::assertTrue($this->options->findByIdForProduct($productId, $activeId)->isActive);
    }

    public function testFindByIdForProductIsScopedToTheProduct(): void
    {
        [$first]  = $this->stagedProduct('opt-scoped-a');
        [$second] = $this->stagedProduct('opt-scoped-b');

        $optionId = CatalogTestDatabase::licenseOption($first, 21);

        self::assertNotNull($this->options->findByIdForProduct($first, $optionId));
        self::assertNull(
            $this->options->findByIdForProduct($second, $optionId),
            'Option ids never leak across products.',
        );
    }

    /**
     * @return list{int, int} [productId, familyId]
     */
    private function stagedProduct(string $slug): array
    {
        $familyId  = CatalogTestDatabase::family(sprintf('%s Family', $slug));
        $productId = CatalogTestDatabase::product(7, $familyId, $slug);

        return [$productId, $familyId];
    }
}
