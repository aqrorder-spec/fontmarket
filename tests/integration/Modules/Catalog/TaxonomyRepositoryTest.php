<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Catalog\Domain\Entities\Category;
use Modules\Catalog\Domain\Enums\TaxonomyType;
use Modules\Catalog\Infrastructure\Repositories\TaxonomyRepository;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\TestCase;

/**
 * Taxonomy repository (CAT-003: filter hanya menampilkan nilai yang
 * valid/aktif — filters show only valid/active values; assignments accept
 * only active ids; map rows are replaced, not accumulated).
 *
 * @covers CAT-003
 */
final class TaxonomyRepositoryTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Catalog';

    private TaxonomyRepository $taxonomy;

    protected function setUp(): void
    {
        parent::setUp();

        CatalogTestDatabase::stage([7]);

        $this->taxonomy = new TaxonomyRepository(
            new \Modules\Catalog\Infrastructure\Models\CategoriesModel(),
            new \Modules\Catalog\Infrastructure\Models\TagsModel(),
        );
    }

    public function testActiveListingHidesInactiveValues(): void
    {
        CatalogTestDatabase::category('txa-serif', 'Serif', true);
        CatalogTestDatabase::category('txa-display', 'Display', false);
        CatalogTestDatabase::tag('txa-retro', 'Retro', true);
        CatalogTestDatabase::tag('txa-hidden', 'Hidden', false);

        $activeCategories = $this->taxonomy->list(TaxonomyType::CATEGORY);
        $activeTags       = $this->taxonomy->list(TaxonomyType::TAG);

        self::assertSame(['Serif'], array_map(
            static fn (Category $category): string => $category->name,
            $activeCategories,
        ));
        self::assertSame(['Retro'], array_map(
            static fn ($tag): string => $tag->name,
            $activeTags,
        ));

        // Admin surface may see the deactivated rows (records preserved).
        $allCategories = $this->taxonomy->list(TaxonomyType::CATEGORY, true);

        self::assertCount(2, $allCategories);
    }

    public function testActiveIdsFiltersUnknownAndInactive(): void
    {
        $active   = CatalogTestDatabase::category('txa-active', 'Active');
        $inactive = CatalogTestDatabase::category('txa-inactive', 'Inactive', false);

        self::assertSame(
            [$active],
            $this->taxonomy->activeIds(TaxonomyType::CATEGORY, [$active, $inactive, 999]),
            'Unknown and inactive ids drop out (CAT-003 active-only).',
        );
    }

    public function testSlugExistsScopesToKind(): void
    {
        CatalogTestDatabase::category('txa-shared', 'Shared Category');

        // Categories and tags are independent namespaces.
        self::assertTrue($this->taxonomy->slugExists(TaxonomyType::CATEGORY, 'txa-shared'));
        self::assertFalse($this->taxonomy->slugExists(TaxonomyType::TAG, 'txa-shared'));
    }

    public function testAssignToProductReplacesBothMaps(): void
    {
        $familyId  = CatalogTestDatabase::family('Taxonomy Map Family');
        $productId = CatalogTestDatabase::product(7, $familyId, 'txa-map-product');

        $oldCategory = CatalogTestDatabase::category('txa-old', 'Old');
        $newCategory = CatalogTestDatabase::category('txa-new', 'New');
        $tag         = CatalogTestDatabase::tag('txa-tag', 'Tagged');

        CatalogTestDatabase::mapCategories($productId, [$oldCategory]);

        $this->taxonomy->assignToProduct($productId, [$newCategory], [$tag]);

        $categoryIds = array_map(
            static fn (array $row): int => (int) $row['id'],
            $this->taxonomy->categoriesForProduct($productId),
        );
        $tagIds = array_map(
            static fn (array $row): int => (int) $row['id'],
            $this->taxonomy->tagsForProduct($productId),
        );

        // Replace semantics: the old mapping is gone, the new ones are set.
        self::assertSame([$newCategory], $categoryIds);
        self::assertSame([$tag], $tagIds);

        $mapped = db()->table('product_category_map')->where('product_id', $productId)->countAllResults();

        self::assertSame(1, $mapped);
    }

    public function testFindByIdResolvesTheKind(): void
    {
        $categoryId = CatalogTestDatabase::category('txa-find', 'Findable');
        // A spacer tag first: AUTOINCREMENT ids are PER-TABLE, so a lone
        // category+tag pair would BOTH be id 1 and the kind-isolation probe
        // below would be ambiguous (findById(CATEGORY, 1) legitimately finds
        // the category). Push the probe tag's id off the category's id.
        CatalogTestDatabase::tag('txa-spacer', 'Spacer Tag');
        $tagId = CatalogTestDatabase::tag('txa-find', 'Findable Tag');

        self::assertNotSame($categoryId, $tagId, 'probe ids must differ for the kind test to mean anything');

        $category = $this->taxonomy->findById(TaxonomyType::CATEGORY, $categoryId);
        $tag      = $this->taxonomy->findById(TaxonomyType::TAG, $tagId);

        self::assertInstanceOf(Category::class, $category);
        self::assertNotInstanceOf(Category::class, $tag);
        self::assertNull($this->taxonomy->findById(TaxonomyType::CATEGORY, $tagId), 'Kinds do not cross-resolve.');
    }

    public function testInsertAndUpdateKeepRows(): void
    {
        $id = $this->taxonomy->insert(
            TaxonomyType::CATEGORY,
            Category::draft(name: 'Inserted', slug: 'txa-inserted'),
        );

        $value = $this->taxonomy->findById(TaxonomyType::CATEGORY, $id);

        self::assertNotNull($value);
        self::assertTrue($value->isActive);

        $this->taxonomy->update(TaxonomyType::CATEGORY, $value->withDetails('Renamed', false));

        $updated = $this->taxonomy->findById(TaxonomyType::CATEGORY, $id);

        self::assertSame('Renamed', $updated?->name);
        self::assertFalse($updated?->isActive, 'Deactivation keeps the row (records preserved).');
    }
}
