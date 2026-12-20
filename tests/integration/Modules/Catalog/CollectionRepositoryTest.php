<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Catalog\Domain\Contracts\CollectionRepositoryInterface;
use Modules\Catalog\Domain\Entities\Collection;
use Modules\Catalog\Infrastructure\DatabaseProvider;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\TestCase;

/**
 * Collection repository coverage (CAT-009): CRUD, ordered attach/detach,
 * visibility gate and — the acceptance rule — published-only product
 * projections (attached drafts/suspended/archived rows are omitted from
 * every public read).
 *
 * @covers CAT-009
 */
final class CollectionRepositoryTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Catalog';

    private const CREATOR = 7;

    private CollectionRepositoryInterface $repository;

    protected function setUp(): void
    {
        parent::setUp();

        CatalogTestDatabase::stage([self::CREATOR]);
        CatalogTestDatabase::ensureCollections();

        $this->repository = DatabaseProvider::collectionRepository();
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

    public function testInsertFindAndUpdate(): void
    {
        $id = $this->repository->insert(Collection::draft('Editorial Picks', 'repo-editorial', 'Best of 2026', true));

        $loaded = $this->repository->findById($id);

        self::assertNotNull($loaded);
        self::assertSame('repo-editorial', $loaded->slug);
        self::assertSame('Editorial Picks', $loaded->title);
        self::assertSame('Best of 2026', $loaded->description);
        self::assertTrue($loaded->isVisible);

        $this->repository->update($loaded->with(title: 'Editorial Picks 2027', description: null, isVisible: false));

        $reloaded = $this->repository->findById($id);
        self::assertSame('Editorial Picks 2027', $reloaded->title);
        self::assertNull($reloaded->description);
        self::assertFalse($reloaded->isVisible);
    }

    public function testSlugUniquenessCheck(): void
    {
        $this->repository->insert(Collection::draft('First', 'repo-slug-taken'));

        self::assertTrue($this->repository->slugExists('repo-slug-taken'));
        self::assertFalse($this->repository->slugExists('repo-slug-free'));
    }

    public function testFindBySlugRespectsVisibility(): void
    {
        $visibleId = $this->repository->insert(Collection::draft('Visible', 'repo-visible'));
        $this->repository->insert(Collection::draft('Hidden', 'repo-hidden', null, false));

        self::assertNotNull($this->repository->findBySlug('repo-visible'));
        self::assertNull($this->repository->findBySlug('repo-hidden'), 'Hidden collections never resolve publicly.');
        self::assertNotNull($this->repository->findBySlug('repo-hidden', true), 'Admin lookups may resolve hidden collections.');
        self::assertSame($visibleId, $this->repository->findById($visibleId)->id);
    }

    public function testListFiltersHiddenByDefault(): void
    {
        $this->repository->insert(Collection::draft('Visible A', 'repo-list-a'));
        $this->repository->insert(Collection::draft('Hidden B', 'repo-list-b', null, false));

        $visible = $this->repository->list(false);
        $all     = $this->repository->list(true);

        self::assertSame(['Visible A'], array_map(static fn (Collection $c): string => $c->title, $visible));
        self::assertCount(2, $all);
    }

    public function testAttachDetachesAndCountsPositions(): void
    {
        $collectionId = $this->repository->insert(Collection::draft('Order', 'repo-order'));

        $first   = $this->productInOwnFamily('repo-order-first');
        $second  = $this->productInOwnFamily('repo-order-second');
        $removed = $this->productInOwnFamily('repo-order-removed');

        $this->repository->attachProduct($collectionId, $first);
        $this->repository->attachProduct($collectionId, $second);
        $this->repository->attachProduct($collectionId, $removed);

        self::assertTrue($this->repository->productAttached($collectionId, $second));

        // Positions appended at the tail: first=1, second=2, removed=3.
        $row = db()->table('collection_products')
            ->where('collection_id', $collectionId)
            ->where('product_id', $second)
            ->get()
            ->getRowArray();
        self::assertSame(2, (int) $row['sort_order']);

        $this->repository->detachProduct($collectionId, $removed);

        self::assertFalse($this->repository->productAttached($collectionId, $removed));
    }

    public function testDeleteRemovesCollectionAndMapRows(): void
    {
        $collectionId = $this->repository->insert(Collection::draft('Doomed', 'repo-doomed'));

        $productId = $this->productInOwnFamily('repo-doomed-product');

        $this->repository->attachProduct($collectionId, $productId);

        $this->repository->delete($collectionId);

        self::assertNull($this->repository->findById($collectionId));

        $mapRows = db()->table('collection_products')->where('collection_id', $collectionId)->get()->getResultArray();
        self::assertSame([], $mapRows, 'Map rows cascade on delete.');

        $productRow = db()->table('products')->where('id', $productId)->get()->getRowArray();
        self::assertNotNull($productRow, 'Attached products are untouched by a collection delete.');
    }

    public function testPublishedOnlyProjectionAndCounts(): void
    {
        $collectionId = $this->repository->insert(Collection::draft('Mixed', 'repo-mixed'));

        $published = $this->productInOwnFamily('repo-mixed-published', 'published');
        $draft     = $this->productInOwnFamily('repo-mixed-draft', 'draft');
        $archived  = $this->productInOwnFamily('repo-mixed-archived', 'archived');

        foreach ([$draft, $published, $archived] as $productId) {
            $this->repository->attachProduct($collectionId, $productId);
        }

        $cards = $this->repository->listPublishedProductCards($collectionId);

        // CAT-009 acceptance: only the published product is projected.
        self::assertSame(['repo-mixed-published'], array_column($cards, 'slug'));
        self::assertNotEmpty($cards[0]['family_name']);

        $counts = $this->repository->publishedProductCounts();
        self::assertSame(1, $counts[$collectionId]);
    }

    public function testOrderedProjectionFollowsCurationOrder(): void
    {
        $collectionId = $this->repository->insert(Collection::draft('Ordered', 'repo-ordered'));

        $later = $this->productInOwnFamily('repo-ordered-later');
        $first = $this->productInOwnFamily('repo-ordered-first');

        // Attach in reverse id order — the curation order must win over ids.
        $this->repository->attachProduct($collectionId, $later);
        $this->repository->attachProduct($collectionId, $first);

        $cards = $this->repository->listPublishedProductCards($collectionId);

        self::assertSame(
            ['repo-ordered-later', 'repo-ordered-first'],
            array_column($cards, 'slug'),
            'Curation order (attach order) drives the projection, not product ids.',
        );
    }
}
