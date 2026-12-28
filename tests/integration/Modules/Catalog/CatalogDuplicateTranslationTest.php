<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Authorization\Permissions;
use Modules\Catalog\Domain\Entities\Category;
use Modules\Catalog\Domain\Entities\Collection;
use Modules\Catalog\Domain\Entities\Product;
use Modules\Catalog\Domain\Enums\TaxonomyType;
use Modules\Catalog\Domain\Exceptions\InvalidCollection;
use Modules\Catalog\Domain\Exceptions\InvalidLicenseOption;
use Modules\Catalog\Domain\Exceptions\InvalidTaxonomyValue;
use Modules\Catalog\Domain\Exceptions\ProductNotEditable;
use Modules\Catalog\Domain\Exceptions\ProductSlugTaken;
use Modules\Catalog\Infrastructure\DatabaseProvider;
use Tests\Support\Catalog\CatalogCommandsFactory;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\Catalog\SpyAuditWriter;
use Tests\Support\Catalog\StubLicenseOptionQuery;
use Tests\Support\TestCase;

/**
 * PM3-REM-01 (PM-AUD-03 finding PM3-CAT-02, 2026-12-28): the Catalog
 * commands pre-check their UNIQUE anchors and answer typed — but the racing
 * duplicate (the pre-check passed, another writer inserted first) died as a
 * RAW "UNIQUE constraint failed" on the floor constraint, because the
 * repositories carried no translation. The translation now lives where the
 * anchor lives — in the repository: classify the duplicate on the table,
 * VERIFY by the anchor re-read, answer the typed exception the command
 * already promises. These lanes drive the REAL repositories against a
 * pre-seeded winner (the thrown CI4 shape, the SQLite lane's native posture);
 * the silent insertID-0 shape is proven on the real engine by
 * CatalogProductCreateRaceTest.
 *
 * Also the first lanes ever for the two typed surfaces the audit found under
 * no test: ProductSlugTaken (the pre-check path) and ProductNotEditable.
 *
 * @covers PM3-CAT-02
 */
final class CatalogDuplicateTranslationTest extends TestCase
{
    use DatabaseTestTrait;

    protected $namespace = 'Modules\Catalog';

    private const OWNER = 7;

    protected function setUp(): void
    {
        parent::setUp();

        CatalogTestDatabase::stageAll([self::OWNER]);
    }

    public function testTheProductSlugAnchorAnswersProductSlugTakenOnTheRacingInsert(): void
    {
        $familyId = CatalogTestDatabase::family();
        CatalogTestDatabase::product(self::OWNER, $familyId, 'raced-product-slug', 'draft');
        $siblingFamilyId = CatalogTestDatabase::family('Raced Sibling Family');

        $racer = Product::draft(self::OWNER, $siblingFamilyId, 'raced-product-slug', 'Raced Product');

        try {
            DatabaseProvider::productRepository()->insert($racer);
            $this->fail('The racing insert must not land a second product on the slug.');
        } catch (ProductSlugTaken $typed) {
            $this->assertStringContainsString('raced-product-slug', $typed->getMessage());
        }
    }

    public function testTheCollectionSlugAnchorAnswersInvalidCollectionOnTheRacingInsert(): void
    {
        CatalogTestDatabase::collection('raced-collection-slug', 'Winner');
        $racer = Collection::draft('Racer', 'raced-collection-slug');

        $this->expectException(InvalidCollection::class);
        DatabaseProvider::collectionRepository()->insert($racer);
    }

    public function testTheTaxonomySlugAnchorAnswersInvalidTaxonomyValueOnTheRacingInsert(): void
    {
        CatalogTestDatabase::category('raced-category-slug', 'Winner');
        $racer = Category::draft('Racer', 'raced-category-slug');

        $this->expectException(InvalidTaxonomyValue::class);
        DatabaseProvider::taxonomyRepository()->insert(TaxonomyType::CATEGORY, $racer);
    }

    public function testTheCollectionProductPairAnswersProductAlreadyAttachedOnTheRacingAttach(): void
    {
        $familyId      = CatalogTestDatabase::family();
        $productId     = CatalogTestDatabase::product(self::OWNER, $familyId, 'raced-attach-product', 'draft');
        $collectionId  = CatalogTestDatabase::collection('raced-attach-collection', 'Winner');
        CatalogTestDatabase::attachToCollection($collectionId, $productId);

        $this->expectException(InvalidCollection::class);
        DatabaseProvider::collectionRepository()->attachProduct($collectionId, $productId);
    }

    public function testDuplicateTemplateIdsInPricingAnswerInvalidLicenseOptionInsteadOfAUniqueDeath(): void
    {
        $familyId  = CatalogTestDatabase::family();
        $productId = CatalogTestDatabase::product(self::OWNER, $familyId, 'raced-pricing-dupes', 'draft');
        CatalogTestDatabase::licenseTemplate(1);

        $this->expectException(InvalidLicenseOption::class);
        CatalogCommandsFactory::setProductPricing(new StubLicenseOptionQuery([['id' => 1]]), new SpyAuditWriter())->handle(
            $this->actorContext(self::OWNER, ['creator'], [Permissions::CATALOG_PRODUCTS_MANAGE]),
            $productId,
            ['priceMinor' => 100, 'currency' => 'USD'],
            [['templateId' => 1], ['templateId' => 1]],
        );
    }

    public function testTheProductSlugPreCheckAnswersProductSlugTaken(): void
    {
        $familyId = CatalogTestDatabase::family();
        CatalogTestDatabase::product(self::OWNER, $familyId, 'precheck-product-slug', 'draft');
        CatalogTestDatabase::family('Precheck Family');

        $this->expectException(ProductSlugTaken::class);
        CatalogCommandsFactory::createProduct(new SpyAuditWriter())->handle(
            $this->actorContext(self::OWNER, ['creator'], [Permissions::CATALOG_PRODUCTS_MANAGE]),
            ['slug' => 'precheck-product-slug', 'displayName' => 'Precheck', 'familyName' => 'Precheck Family'],
        );
    }

    public function testAProductOutsideTheEditableStatesAnswersProductNotEditable(): void
    {
        $familyId  = CatalogTestDatabase::family();
        $productId = CatalogTestDatabase::product(self::OWNER, $familyId, 'not-editable-published', 'published');

        $this->expectException(ProductNotEditable::class);
        CatalogCommandsFactory::setProductPricing(new StubLicenseOptionQuery([['id' => 1]]), new SpyAuditWriter())->handle(
            $this->actorContext(self::OWNER, ['creator'], [Permissions::CATALOG_PRODUCTS_MANAGE]),
            $productId,
            ['priceMinor' => 100, 'currency' => 'USD'],
            [],
        );
    }
}
