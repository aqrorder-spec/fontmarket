<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\Catalog\Application\Queries\CollectionsQuery;
use Modules\Catalog\Infrastructure\DatabaseProvider;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\TestCase;

/**
 * HTTP + query behavior of the public collections surface (CAT-009):
 *
 *   - /catalog/collections renders VISIBLE collections only, with
 *     PUBLISHED product counts;
 *   - /catalog/collections/{slug} renders the ordered PUBLISHED products
 *     only (attached drafts/archived are omitted — the acceptance rule);
 *   - hidden collections 404;
 *   - the product detail page renders the derived related-fonts section
 *     (published siblings only).
 *
 * @covers CAT-009
 */
final class CollectionsPageTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Catalog';

    private const CREATOR = 7;

    private CollectionsQuery $collectionsQuery;

    protected function setUp(): void
    {
        parent::setUp();

        CatalogTestDatabase::stage([self::CREATOR]);
        CatalogTestDatabase::ensureCollections();

        $this->collectionsQuery = new CollectionsQuery(DatabaseProvider::collectionRepository());
    }

    /**
     * One product per family (products.font_family_id is UNIQUE — REA-MAP
     * §10), so every product fixture gets its own family.
     */
    private function productInOwnFamily(string $slug, string $status = 'published'): int
    {
        $familyId = CatalogTestDatabase::family(sprintf('%s Family', ucfirst($slug)));

        return CatalogTestDatabase::product(self::CREATOR, $familyId, $slug, $status);
    }

    protected function tearDown(): void
    {
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testIndexRendersVisibleCollectionsOnly(): void
    {
        $visibleId = CatalogTestDatabase::collection('page-visible', 'Page Visible');
        CatalogTestDatabase::collection('page-hidden', 'Page Hidden', false);

        $published = $this->productInOwnFamily('page-index-published', 'published');
        $draft     = $this->productInOwnFamily('page-index-draft', 'draft');

        CatalogTestDatabase::attachToCollection($visibleId, $published, 1);
        CatalogTestDatabase::attachToCollection($visibleId, $draft, 2);

        $result = $this->get('catalog/collections');

        $result->assertStatus(200);
        $result->assertSee('Page Visible');
        $result->assertDontSee('Page Hidden');
        // CAT-009: the index count reflects PUBLISHED products only
        // (the attached draft stays out of both the count and the cards).
        $result->assertSee('1 published font families');

        // Query-level equivalence: the same rule the repository enforces.
        $cards = $this->collectionsQuery->listVisible();
        self::assertCount(1, $cards);
        self::assertSame(1, $cards[0]['productCount']);
    }

    public function testEmptyIndexRendersGuidanceState(): void
    {
        $result = $this->get('catalog/collections');

        $result->assertStatus(200);
        $result->assertSee('No collections curated yet');
    }

    public function testDetailRendersOrderedPublishedProductsOnly(): void
    {
        $collectionId = CatalogTestDatabase::collection('page-detail', 'Page Detail');

        $later    = $this->productInOwnFamily('page-detail-later', 'published');
        $first    = $this->productInOwnFamily('page-detail-first', 'published');
        $draft    = $this->productInOwnFamily('page-detail-draft', 'draft');
        $archived = $this->productInOwnFamily('page-detail-archived', 'archived');

        CatalogTestDatabase::attachToCollection($collectionId, $later, 1);
        CatalogTestDatabase::attachToCollection($collectionId, $first, 2);
        CatalogTestDatabase::attachToCollection($collectionId, $draft, 3);
        CatalogTestDatabase::attachToCollection($collectionId, $archived, 4);

        $result = $this->get('catalog/collections/page-detail');

        $result->assertStatus(200);
        $result->assertSee('Page Detail');
        $result->assertSee('page-detail-later');
        $result->assertSee('page-detail-first');
        // CAT-009: drafts/archived never surface in a public collection.
        $result->assertDontSee('page-detail-draft');
        $result->assertDontSee('page-detail-archived');

        // Query-level: ordered by curation position, published only.
        $payload = $this->collectionsQuery->findVisibleBySlug('page-detail');
        self::assertSame(['page-detail-later', 'page-detail-first'], array_column($payload['products'], 'slug'));
    }

    public function testHiddenCollectionIs404(): void
    {
        CatalogTestDatabase::collection('page-404', 'Hidden Forever', false);

        $result = $this->get('catalog/collections/page-404');

        $result->assertStatus(404);
        self::assertNull($this->collectionsQuery->findVisibleBySlug('page-404'));
    }

    public function testUnknownCollectionIs404(): void
    {
        $result = $this->get('catalog/collections/ghost-collection');

        $result->assertStatus(404);
    }

    public function testProductDetailRendersDerivedRelatedFonts(): void
    {
        $anchor  = $this->productInOwnFamily('page-related-anchor', 'published');
        $sibling = $this->productInOwnFamily('page-related-sibling', 'published');
        $draft   = $this->productInOwnFamily('page-related-draft', 'draft');

        $categoryId = CatalogTestDatabase::category('page-related', 'Page Related');

        CatalogTestDatabase::mapCategories($anchor, [$categoryId]);
        CatalogTestDatabase::mapCategories($sibling, [$categoryId]);
        CatalogTestDatabase::mapCategories($draft, [$categoryId]);

        $result = $this->get('catalog/products/page-related-anchor');

        $result->assertStatus(200);
        $result->assertSee('Related fonts');
        $result->assertSee('page-related-sibling');
        // CAT-009 acceptance: unpublished products never appear as recommendations.
        $result->assertDontSee('page-related-draft');
    }
}
