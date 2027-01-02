<?php

declare(strict_types=1);

namespace Tests\Common;

use Common\Authorization\ActorContext;
use Common\Authorization\Permissions;
use Common\Cache\CacheAside;
use Modules\Catalog\Application\Queries\CollectionsQuery;
use Modules\Catalog\Application\Queries\TaxonomyQuery;
use Modules\Catalog\Config\Services as CatalogServices;
use Modules\Catalog\Domain\Enums\TaxonomyType;
use Modules\Creator\Application\UpdateStore;
use Modules\Creator\Config\Services as CreatorServices;
use Modules\Creator\Infrastructure\Repositories\CreatorStoreRepository;
use Modules\Settings\Application\SettingsService;
use Modules\Settings\Config\Services as SettingsServices;
use Tests\Support\Catalog\CatalogCommandsFactory;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\Catalog\SpyAuditWriter;
use Tests\Support\Catalog\SpyOutbox;
use Tests\Support\Creator\CreatorTestDatabase;
use Tests\Support\TestCase;

/**
 * Phase-6 cache-aside END-TO-END evidence (PRD §15.2) over the real
 * modules: for each cached public seam the test proves, with the suite's
 * DBQuery-event statement counter (the ERN-7 instrumentation):
 *
 *   1. the FIRST read computes (repository statements > 0) and populates
 *      the cache;
 *   2. the SECOND read is served from the cache — ZERO SQL statements —
 *      with identical content;
 *   3. the WRITE use case (real command, real transaction) bumps the
 *      namespace version after commit, so the THIRD read recomputes and
 *      returns the NEW state.
 *
 * This lane opts INTO the cache via CacheAside::enable() (the default
 * testing posture is pass-through — fixtures stage rows directly and
 * must not fight a warm cache; see the CacheAside docblock).
 *
 * @covers PRD §15.2 (cache-aside + write-use-case invalidation)
 */
final class CacheAsideInvalidationTest extends TestCase
{
    private const OWNER = 7;

    private int $dbQueries = 0;

    /** @var callable|null */
    private $dbListener = null;

    protected function setUp(): void
    {
        parent::setUp();

        \Tests\Support\Table::truncateMaster();

        // In-process service resolution (no HTTP request in this lane, so
        // pre_system never fires) — mirror the production wiring that the
        // page-driven feature tests get for free via their requests.
        \Config\Services::registerModules();

        CacheAside::enable();

        $this->dbQueries = 0;

        $this->dbListener = function (): void {
            $this->dbQueries++;
        };

        \CodeIgniter\Events\Events::on('DBQuery', $this->dbListener);
    }

    protected function tearDown(): void
    {
        if ($this->dbListener !== null) {
            \CodeIgniter\Events\Events::removeListener('DBQuery', $this->dbListener);
        }

        CacheAside::disable();

        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // catalog.taxonomy
    // ----------------------------------------------------------------

    public function testTaxonomyFiltersAreCachedAndInvalidatedByTheWriteCommand(): void
    {
        $id = CatalogTestDatabase::category('phase-six-cat', 'Phase Six Category');

        $query = CatalogServices::taxonomyQuery();

        $first = $query->listActiveCategories();
        $this->assertComputedThenServedFromCache(
            fn (): array => $query->listActiveCategories(),
            $first,
            'taxonomy categories',
        );

        $names = array_column($first, 'name');
        self::assertContains('Phase Six Category', $names);

        // The write use case: rename through the REAL command (transaction
        // + audit + post-commit invalidation).
        CatalogCommandsFactory::updateTaxonomyValue(new SpyAuditWriter())
            ->handle(
                $this->actorContext(1, ['admin'], [Permissions::CATALOG_TAXONOMY_MANAGE]),
                TaxonomyType::CATEGORY,
                $id,
                'Renamed Category',
                true,
            );

        $this->dbQueries = 0;

        $after = $query->listActiveCategories();

        self::assertGreaterThan(0, $this->dbQueries, 'invalidation must force a fresh repository read');
        self::assertContains('Renamed Category', array_column($after, 'name'));
        self::assertNotContains('Phase Six Category', array_column($after, 'name'));
    }

    // ----------------------------------------------------------------
    // catalog.collections
    // ----------------------------------------------------------------

    public function testCollectionsIndexIsCachedAndInvalidatedByCuration(): void
    {
        $collectionId = CatalogTestDatabase::collection('phase-six', 'Phase Six Collection');
        $familyId     = CatalogTestDatabase::family('Phase Six Family');
        $productId    = CatalogTestDatabase::product(self::OWNER, $familyId, 'phase-six-product', 'published');

        $query = CatalogServices::collectionsQuery();

        $this->assertComputedThenServedFromCache(
            fn (): array => $query->listVisible(),
            $query->listVisible(),
            'collections index',
        );

        // Before: zero published products in the collection.
        $before = $query->listVisible();
        $entry  = $this->collectionEntry($before, 'phase-six');
        self::assertSame(0, $entry['productCount']);

        // The write use case: attach a published product (curation).
        CatalogCommandsFactory::attachProductToCollection(new SpyAuditWriter())
            ->handle(
                $this->actorContext(1, ['moderator'], [Permissions::CATALOG_COLLECTIONS_MANAGE]),
                $collectionId,
                $productId,
            );

        $this->dbQueries = 0;

        $after = $query->listVisible();

        self::assertGreaterThan(0, $this->dbQueries, 'curation must force a fresh index read');
        self::assertSame(1, $this->collectionEntry($after, 'phase-six')['productCount']);
    }

    // ----------------------------------------------------------------
    // catalog.products (public detail projection)
    // ----------------------------------------------------------------

    public function testPublicDetailIsCachedAndArchivedProductLeavesTheProjection(): void
    {
        $familyId  = CatalogTestDatabase::family('Phase Six Detail Family');
        $productId = CatalogTestDatabase::product(self::OWNER, $familyId, 'phase-six-detail', 'published');
        CatalogTestDatabase::metadata($familyId);

        $query = CatalogServices::publicCatalogQuery();

        $this->assertComputedThenServedFromCache(
            fn (): ?array => $query->findPublishedBySlug('phase-six-detail')?->toArray(),
            $query->findPublishedBySlug('phase-six-detail')?->toArray(),
            'public product detail',
        );

        // The write use case: archive (published → archived — the product
        // must leave the public projection).
        CatalogCommandsFactory::archiveProduct(new SpyOutbox(), new SpyAuditWriter())
            ->handle(
                $this->actorContext(self::OWNER, ['creator'], [Permissions::CATALOG_PRODUCTS_MANAGE]),
                $productId,
            );

        $this->dbQueries = 0;

        $after = $query->findPublishedBySlug('phase-six-detail');

        self::assertGreaterThan(0, $this->dbQueries, 'invalidation must force a fresh detail read');
        self::assertNull($after, 'an archived product must not be served from the cache');
    }

    /**
     * CAT-001 residual (wave 4): published → suspended is a PUBLIC
     * visibility transition exactly like archive — the moderator's
     * suspension must invalidate the public projections with the same
     * post-commit namespace bump (the pre-wave-4 SuspendProduct missed
     * it, so a suspended product kept serving from cache up to the
     * 300 s TTL ceiling).
     */
    public function testPublicDetailIsCachedAndSuspendedProductLeavesTheProjection(): void
    {
        $familyId  = CatalogTestDatabase::family('Phase Six Suspended Family');
        $productId = CatalogTestDatabase::product(self::OWNER, $familyId, 'phase-six-suspended', 'published');
        CatalogTestDatabase::metadata($familyId);

        $query = CatalogServices::publicCatalogQuery();

        $this->assertComputedThenServedFromCache(
            fn (): ?array => $query->findPublishedBySlug('phase-six-suspended')?->toArray(),
            $query->findPublishedBySlug('phase-six-suspended')?->toArray(),
            'public product detail',
        );

        // The write use case: suspend (published → suspended by
        // moderation — the product must leave the public projection).
        CatalogCommandsFactory::suspendProduct(new SpyOutbox(), new SpyAuditWriter())
            ->handle(
                $this->actorContext(self::OWNER, ['moderator'], [Permissions::MODERATION_PRODUCTS_SUSPEND]),
                $productId,
                'policy violation (sample)',
            );

        $this->dbQueries = 0;

        $after = $query->findPublishedBySlug('phase-six-suspended');

        self::assertGreaterThan(0, $this->dbQueries, 'suspension must force a fresh detail read (CAT-001)');
        self::assertNull($after, 'a suspended product must not be served from the cache (CAT-001)');
    }

    // ----------------------------------------------------------------
    // creator.stores (public creator/store profile)
    // ----------------------------------------------------------------

    public function testCreatorProfileIsCachedAndInvalidatedByStoreUpdate(): void
    {
        CreatorTestDatabase::application(self::OWNER, 'approved');
        CreatorTestDatabase::store(self::OWNER, 'phase-six-foundry');

        $query = CreatorServices::creatorPublicProfileQuery();

        $this->assertComputedThenServedFromCache(
            fn (): ?array => $query->forSlug('phase-six-foundry')?->toArray(),
            $query->forSlug('phase-six-foundry')?->toArray(),
            'creator profile',
        );

        // The write use case: the owner renames their public store.
        (new UpdateStore(new CreatorStoreRepository(), new \Tests\Support\Creator\SpyAuditWriter()))
            ->handle(
                $this->actorContext(self::OWNER, ['creator']),
                self::OWNER,
                'phase-six-foundry',
                'Phase Six Foundry',
            );

        $this->dbQueries = 0;

        $after = $query->forSlug('phase-six-foundry');

        self::assertGreaterThan(0, $this->dbQueries, 'the store update must force a fresh profile read');
        self::assertSame('Phase Six Foundry', $after?->displayName);
    }

    // ----------------------------------------------------------------
    // content.pages (D05-BUILD-01, CNT-002: public blog projections)
    // ----------------------------------------------------------------

    public function testTheBlogListIsCachedAndUnpublishInvalidatesImmediately(): void
    {
        // A real users row — articles.author_id is FK-bound (RESTRICT).
        db()->table('users')->insert(['username' => 'ca-' . substr(uniqid('', true), 0, 23)]);
        $authorId = (int) db()->insertID();

        $actor = new ActorContext(
            $authorId,
            'content@example.test',
            ['admin'],
            [Permissions::CONTENT_ARTICLES_MANAGE],
            'req_cache_aside_lane',
        );

        // The write use case FIRST (the published row the cache will hold).
        $article = \Modules\Content\Config\Services::createArticle()->handle($actor, [
            'slug'      => 'cache-aside-post',
            'title'     => 'Cache Aside Post',
            'body_html' => '<p>body</p>',
        ]);
        \Modules\Content\Config\Services::publishArticle()->handle($actor, (int) $article->id);

        $query = \Modules\Content\Config\Services::publishedArticleQuery();

        $this->assertComputedThenServedFromCache(
            fn (): array => $query->listPublished(),
            $query->listPublished(),
            'blog list',
        );

        // The cached list holds the one published card.
        $first = $query->listPublished();
        self::assertContains('cache-aside-post', array_column($first, 'slug'));

        // The write use case: unpublish (the real command, real
        // transaction, post-commit namespace bump — CNT-002).
        \Modules\Content\Config\Services::unpublishArticle()->handle($actor, (int) $article->id);

        $this->dbQueries = 0;

        $after = $query->listPublished();

        self::assertGreaterThan(0, $this->dbQueries, 'unpublish must force a fresh blog list read (CNT-002)');
        self::assertNotContains('cache-aside-post', array_column($after, 'slug'), 'an unpublished article must not be served from the cache');
    }

    // ----------------------------------------------------------------
    // settings (non-sensitive typed settings)
    // ----------------------------------------------------------------

    public function testSettingsTypedReadsCacheAndUpdatesInvalidateImmediately(): void
    {
        $service = new SettingsService(
            SettingsServices::settingStore(),
            new \Tests\Support\Creator\SpyAuditWriter(),
        );

        $before = $service->siteName();

        // The typed read populates the kernel cache (namespace evidence).
        $entries = array_filter(
            service('cache')->getCacheInfo(),
            static fn (string $key): bool => str_starts_with((string) $key, 'fm.settings.'),
        );
        self::assertNotSame([], $entries, 'a typed settings read must populate the settings namespace');

        // The second read is served from the cache with the same value.
        self::assertSame($before, $service->siteName());

        // The write use case: audited update + namespace bump.
        $service->update(self::admin(), 'siteName', 'Phase Six Site', 'phase-6 cache-aside evidence');

        self::assertSame('Phase Six Site', $service->siteName(), 'an update must invalidate the settings cache immediately');
    }

    // ----------------------------------------------------------------
    // Helpers
    // ----------------------------------------------------------------

    /**
     * The shared evidence shape: first read computes (statements > 0),
     * second read is served from the cache (ZERO statements) with
     * identical content.
     *
     * @param callable(): mixed $second
     */
    private function assertComputedThenServedFromCache(callable $second, mixed $first, string $seam): void
    {
        self::assertGreaterThan(
            0,
            $this->dbQueries,
            sprintf('%s: the first read must actually compute (repository statements > 0)', $seam),
        );

        $this->dbQueries = 0;

        $cached = $second();

        self::assertSame(
            0,
            $this->dbQueries,
            sprintf('%s: the second read must be served from the cache with ZERO SQL statements', $seam),
        );
        self::assertSame($first, $cached, sprintf('%s: the cached read must return identical content', $seam));
    }

    /**
     * @param list<array<string, mixed>> $cards
     *
     * @return array<string, mixed>
     */
    private function collectionEntry(array $cards, string $slug): array
    {
        foreach ($cards as $card) {
            if (($card['slug'] ?? null) === $slug) {
                return $card;
            }
        }

        self::fail(sprintf('collection "%s" not found in the index', $slug));
    }

    /**
     * PM5-REM-02 (PM-AUD-05 PM5-ADM-04): the settings update takes the
     * ACTOR CONTEXT — the lane stages the admin the service gate needs.
     */
    private static function admin(): ActorContext
    {
        return new ActorContext(
            1,
            'admin@example.test',
            ['admin'],
            [\Common\Authorization\Permissions::ADMIN_SETTINGS_MANAGE],
            'req_cache_aside_lane',
        );
    }
}
