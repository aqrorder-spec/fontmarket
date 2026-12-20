<?php

declare(strict_types=1);

namespace Tests\Feature\Common;

use CodeIgniter\Events\Events;
use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Common\Authorization\ActorContextFactory;
use Modules\Asset\Config\Services as AssetServices;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;
use Tests\Support\Asset\CountingStorageAdapter;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\Search\SearchTestDatabase;
use Tests\Support\TestCase;

/**
 * ERN-7 regression gate (external audit P1-5): RUNTIME instrumentation of
 * the render path of the critical storefront pages — the public catalog
 * listing, the product detail page, and the search results page.
 *
 * Counters, per request:
 *   - DB: every SQL statement (CI4 fires the DBQuery event per statement
 *     — the total must be CONSTANT across 1/10/max seeded rows, which
 *     proves no per-row queries anywhere in fetch + render: a query
 *     inside the render loop would scale with the row count);
 *   - RBAC: ActorContextFactory::buildCount() (the ERN-2 counter) —
 *     exactly ONE build per request (the filter's); any view-side
 *     authorization re-resolution would add builds;
 *   - storage: the Asset storage seam is bound to CountingStorageAdapter
 *     — ZERO calls expected.
 *
 * The static token guard (NoSideEffectsInViewTest) is the companion
 * evidence; this lane proves the runtime side. The detail-page case also
 * carries CAT-005 coverage: the interactive specimen block (client-side,
 * resources/js/specimen.js) must be present in the rendered markup.
 *
 * @covers CAT-005 PRD PERF-DATA-05 (render-path side-effect freedom, runtime)
 */
final class RenderPathZeroCallsTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;

    /**
     * @var string|null
     */
    protected $namespace = null;

    private const CREATOR = 7;

    /** Listing/detail row shapes: 1 / 10 / max-single-page (24 = PageRequest default). */
    private const ROW_SHAPES = [1, 10, 24];

    /** @var \Closure|null the DBQuery counting listener (removed in tearDown) */
    private ?\Closure $dbListener = null;

    private int $dbQueries = 0;

    protected function setUp(): void
    {
        parent::setUp();

        CatalogTestDatabase::stage([self::CREATOR]);

        // Storage spy bound at the Asset seam; the shared instance is
        // re-created by the request's first resolution (instances reset).
        AssetServices::register();
        AssetServices::bind(StorageAdapterInterface::class, CountingStorageAdapter::class);
        AssetServices::reset();
        CountingStorageAdapter::reset();

        $this->dbQueries = 0;

        $this->dbListener = function (): void {
            $this->dbQueries++;
        };

        Events::on('DBQuery', $this->dbListener);
    }

    protected function tearDown(): void
    {
        if ($this->dbListener !== null) {
            Events::removeListener('DBQuery', $this->dbListener);
        }

        // Restore the module's default adapter binding + clear shared instances.
        AssetServices::register();
        AssetServices::reset();

        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testCatalogListingQueryCountIsIndependentOfRowCount(): void
    {
        $counts = [];

        foreach (self::ROW_SHAPES as $productCount) {
            $this->stageCatalogRows($productCount);
            $this->resetRuntimeCounters();

            $result = $this->get('catalog/products');

            $result->assertStatus(200);
            $result->assertSee(sprintf('Render Family %02d', $productCount));

            $counts[$productCount] = $this->dbQueries;

            $this->assertRuntimeBounds(sprintf('listing with %d products', $productCount));
        }

        self::assertSame(
            1,
            count(array_unique($counts)),
            sprintf('DB statement count must be constant across row shapes (got %s).', json_encode($counts)),
        );
        self::assertGreaterThan(0, $counts[1], 'Sanity: the listing request must actually query.');
    }

    public function testProductDetailQueryCountIsIndependentOfStyleAndOptionCounts(): void
    {
        $counts = [];

        foreach (self::ROW_SHAPES as $rowShape) {
            $this->stageDetailRows($rowShape);
            $this->resetRuntimeCounters();

            $result = $this->get('catalog/products/render-detail');

            $result->assertStatus(200);
            $result->assertSee(sprintf('Render Style %02d', $rowShape));
            // CAT-005: the interactive specimen block (progressive
            // enhancement over resources/js/specimen.js) renders.
            $result->assertSee('Try it');

            $counts[$rowShape] = $this->dbQueries;

            $this->assertRuntimeBounds(sprintf('detail with %d styles/options', $rowShape));
        }

        self::assertSame(
            1,
            count(array_unique($counts)),
            sprintf('DB statement count must be constant across style/option shapes (got %s).', json_encode($counts)),
        );
        self::assertGreaterThan(0, $counts[1], 'Sanity: the detail request must actually query.');
    }

    public function testSearchResultsQueryCountIsIndependentOfRowCount(): void
    {
        $counts = [];

        foreach ([1, 10, 20] as $productCount) {
            \Tests\Support\Table::truncateMaster();
            SearchTestDatabase::ensureTables();

            foreach (range(1, $productCount) as $id) {
                SearchTestDatabase::product($id, [
                    'display_name' => sprintf('Render Search %02d', $id),
                    'slug'         => sprintf('render-search-%02d', $id),
                    'status'       => 'published',
                ]);
            }

            $this->resetRuntimeCounters();

            $result = $this->get('search');

            $result->assertStatus(200);
            $result->assertSee(sprintf('Render Search %02d', $productCount));

            $counts[$productCount] = $this->dbQueries;

            $this->assertRuntimeBounds(sprintf('search page with %d products', $productCount));
        }

        self::assertSame(
            1,
            count(array_unique($counts)),
            sprintf('DB statement count must be constant across row shapes (got %s).', json_encode($counts)),
        );
        self::assertGreaterThan(0, $counts[1], 'Sanity: the search request must actually query.');
    }

    // ----------------------------------------------------------------
    // Staging + instrumentation helpers
    // ----------------------------------------------------------------

    private function resetRuntimeCounters(): void
    {
        $this->dbQueries = 0;
        CountingStorageAdapter::reset();
        ActorContextFactory::resetBuildCount();
    }

    /**
     * Per-request runtime bounds: exactly ONE RBAC context build (the
     * request filter's — view-side authorization work would add builds)
     * and ZERO storage-seam calls.
     */
    private function assertRuntimeBounds(string $context): void
    {
        self::assertSame(
            1,
            ActorContextFactory::buildCount(),
            sprintf('%s: exactly one ActorContext build per request expected.', $context),
        );
        self::assertSame(
            0,
            CountingStorageAdapter::totalCalls(),
            sprintf('%s: the render path must not touch object storage.', $context),
        );
    }

    private function stageCatalogRows(int $productCount): void
    {
        \Tests\Support\Table::truncateMaster();

        foreach (range(1, $productCount) as $index) {
            $familyId = CatalogTestDatabase::family(sprintf('Render Family %02d', $index));
            CatalogTestDatabase::metadata($familyId);
            CatalogTestDatabase::product(self::CREATOR, $familyId, sprintf('render-product-%02d', $index), 'published');
        }
    }

    private function stageDetailRows(int $rowShape): void
    {
        \Tests\Support\Table::truncateMaster();

        $familyId = CatalogTestDatabase::family('Render Detail Family');
        CatalogTestDatabase::metadata($familyId);

        $productId = CatalogTestDatabase::product(
            self::CREATOR,
            $familyId,
            'render-detail',
            'published',
        );

        foreach (range(1, $rowShape) as $index) {
            CatalogTestDatabase::style($familyId, sprintf('Render Style %02d', $index), $index);
        }

        foreach (range(81, 80 + $rowShape) as $templateIndex => $templateId) {
            CatalogTestDatabase::licenseTemplate($templateId, [
                'name' => sprintf('Render License %02d', $templateIndex + 1),
            ]);
            CatalogTestDatabase::licenseOption($productId, $templateId);
        }
    }
}
