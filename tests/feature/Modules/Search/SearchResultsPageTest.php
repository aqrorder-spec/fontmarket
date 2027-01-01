<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Search;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Search\SearchTestDatabase;
use Tests\Support\TestCase;

/**
 * HTTP behavior of the public search surface (SRC-001/002/003; feature
 * lane): unpublished products never in results, term search over the text
 * columns and tags (SQLite test connection → the adapter's LIKE fallback
 * branch; the FULLTEXT branch needs MySQL at the owner gate — WAV-01),
 * filter combinations, deterministic/paginated results, empty-query
 * behavior, invalid-input error states, and the JSON suggest endpoint.
 *
 * The stand-in tables stage the exact column assumptions of
 * PublishedProductProjection (single reconciliation point with the
 * parallel Catalog module's migration).
 *
 * @covers SRC-001 SRC-002 SRC-003
 */
final class SearchResultsPageTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    /**
     * No module migrations of its own (Search owns no tables); stand-in
     * Catalog tables are staged/destroyed explicitly per test.
     */
    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    protected function setUp(): void
    {
        parent::setUp();

        SearchTestDatabase::ensureTables();

        SearchTestDatabase::category(1, 'display');
        SearchTestDatabase::category(2, 'text');
        SearchTestDatabase::tag(1, 'editorial');
        SearchTestDatabase::tag(2, 'vintage');
    }

    protected function tearDown(): void
    {
        SearchTestDatabase::dropTables();

        parent::tearDown();
    }

    public function testEmptyQueryRendersPublishedProductsOnly(): void
    {
        $this->stageProduct(1, 'Grotesk Sans', 'published', ['classification' => 'sans']);
        $this->stageProduct(2, 'Draft Grotesk', 'draft');
        $this->stageProduct(3, 'Submitted Sans', 'submitted');
        $this->stageProduct(4, 'Rejected Serif', 'rejected');
        $this->stageProduct(5, 'Suspended Mono', 'suspended');
        $this->stageProduct(6, 'Archived Display', 'archived');
        $this->stageProduct(7, 'Under Review Sans', 'under_review');
        $this->stageProduct(8, 'Changes Requested Serif', 'changes_requested');

        $result = $this->get('search');

        $result->assertStatus(200);
        $result->assertSee('Grotesk Sans');
        $result->assertDontSee('Draft Grotesk');
        $result->assertDontSee('Submitted Sans');
        $result->assertDontSee('Rejected Serif');
        $result->assertDontSee('Suspended Mono');
        $result->assertDontSee('Archived Display');
        $result->assertDontSee('Under Review Sans');
        $result->assertDontSee('Changes Requested Serif');
        $result->assertSee('1 product');
    }

    public function testEmptyCatalogRendersGuidanceState(): void
    {
        $result = $this->get('search');

        $result->assertStatus(200);
        $result->assertSee('Enter a search term or pick filters to explore the published catalog.');
    }

    public function testTermSearchMatchesTextColumnsButNeverUnpublishedRows(): void
    {
        $this->stageProduct(1, 'Grotesk Sans', 'published', ['foundry' => 'Foundry One']);
        $this->stageProduct(2, 'Draft Grotesk', 'draft', ['foundry' => 'Foundry One']);

        $result = $this->get('search?q=Grotesk');

        $result->assertStatus(200);
        $result->assertSee('Grotesk Sans');
        $result->assertDontSee('Draft Grotesk');
    }

    public function testTermSearchMatchesDescriptionAndFoundry(): void
    {
        $this->stageProduct(1, 'Grotesk Sans', 'published', ['short_description' => 'A geometric sans family']);
        $this->stageProduct(2, 'Serif Classic', 'published', ['foundry' => 'Foundry Two']);

        $byDescription = $this->get('search?q=geometric+sans+family');
        $byDescription->assertStatus(200);
        $byDescription->assertSee('Grotesk Sans');
        $byDescription->assertDontSee('Serif Classic');

        $byFoundry = $this->get('search?q=Foundry+Two');
        $byFoundry->assertStatus(200);
        $byFoundry->assertSee('Serif Classic');
        $byFoundry->assertDontSee('Grotesk Sans');
    }

    public function testTermSearchMatchesTagNames(): void
    {
        $this->stageProduct(1, 'Grotesk Sans', 'published');
        SearchTestDatabase::mapTag(1, 2); // tag 2: vintage

        $result = $this->get('search?q=vintage');

        $result->assertStatus(200);
        $result->assertSee('Grotesk Sans');
    }

    public function testCombinedFiltersNarrowResults(): void
    {
        $this->stageProduct(1, 'Grotesk Sans', 'published', ['classification' => 'sans', 'amount_minor' => 1900]);
        $this->stageProduct(2, 'Sans Cheap', 'published', ['classification' => 'sans', 'amount_minor' => 500]);
        $this->stageProduct(3, 'Serif Classic', 'published', ['classification' => 'serif', 'amount_minor' => 1900]);
        SearchTestDatabase::mapCategory(1, 1); // category 1: display

        $result = $this->get('search?classification=sans&price_min=1500');

        $result->assertStatus(200);
        $result->assertSee('Grotesk Sans');
        $result->assertDontSee('Sans Cheap');
        $result->assertDontSee('Serif Classic');

        $byCategory = $this->get('search?category=display');

        $byCategory->assertStatus(200);
        $byCategory->assertSee('Grotesk Sans');
        $byCategory->assertDontSee('Serif Classic');
    }

    public function testPriceSortOrdersResultsDeterministically(): void
    {
        $this->stageProduct(1, 'Cheap Font', 'published', ['amount_minor' => 500]);
        $this->stageProduct(2, 'Mid Font', 'published', ['amount_minor' => 1500]);
        $this->stageProduct(3, 'Pricey Font', 'published', ['amount_minor' => 3500]);

        $body = (string) $this->get('search?sort=price_asc')->getBody();

        $cheap  = strpos($body, 'Cheap Font');
        $mid    = strpos($body, 'Mid Font');
        $pricey = strpos($body, 'Pricey Font');

        $this->assertNotFalse($cheap);
        $this->assertNotFalse($mid);
        $this->assertNotFalse($pricey);
        $this->assertTrue($cheap < $mid && $mid < $pricey, 'price_asc must render cheapest first with stable order.');
    }

    public function testPaginationIsStableAcrossRepeatedRequests(): void
    {
        // Distinct published_at (id-derived) → deterministic newest order.
        $this->stageProduct(1, 'Font One');
        $this->stageProduct(2, 'Font Two');
        $this->stageProduct(3, 'Font Three');
        $this->stageProduct(4, 'Font Four');
        $this->stageProduct(5, 'Font Five');

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $result = $this->get('search?perPage=3&page=2&sort=newest');

            $result->assertStatus(200);
            $result->assertSee('Font One');
            $result->assertSee('Font Two');
            $result->assertDontSee('Font Three');
            $result->assertDontSee('Font Four');
            $result->assertDontSee('Font Five');
            $result->assertSee('Page 2 of 2');
            $result->assertSee('(5 products)');
        }
    }

    public function testUnknownSortFallsBackToDefaultWithoutError(): void
    {
        $this->stageProduct(1, 'Grotesk Sans', 'published');

        $result = $this->get('search?sort=popularity');

        $result->assertStatus(200);
        $result->assertSee('Grotesk Sans');
    }

    public function testOverlongTermRendersErrorState(): void
    {
        $this->stageProduct(1, 'Grotesk Sans', 'published');

        $result = $this->get('search?q=' . str_repeat('a', 121));

        $result->assertStatus(200);
        $result->assertSee('The search term must be at most 120 characters.');
        $result->assertDontSee('Grotesk Sans');
    }

    public function testInvalidClassificationRendersValidationError(): void
    {
        $result = $this->get('search?classification=grunge');

        $result->assertStatus(200);
        $result->assertSee('Please check your search parameters and try again.');
    }

    public function testInvertedPriceRangeRendersErrorState(): void
    {
        $result = $this->get('search?price_min=3000&price_max=100');

        $result->assertStatus(200);
        $result->assertSee('Price range is inverted');
    }

    public function testSuggestReturnsPublishedPrefixMatchesOnly(): void
    {
        $this->stageProduct(1, 'Grotesk Sans', 'published');
        $this->stageProduct(2, 'Grotesk Draft', 'draft');

        $result = $this->get('search/suggest?q=Grotesk');

        $result->assertStatus(200);

        $decoded = json_decode((string) $result->getJSON(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame([['type' => 'product', 'text' => 'Grotesk Sans', 'slug' => 'font-1']], $decoded['suggestions']);
    }

    public function testSuggestBlankTermReturnsErrorEnvelope(): void
    {
        $result = $this->get('search/suggest?q=');

        $result->assertStatus(422);

        $decoded = json_decode((string) $result->getJSON(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('SEARCH_TERM_INVALID', $decoded['error']['code']);
        $this->assertArrayHasKey('request_id', $decoded['error']);
        $this->assertArrayHasKey('errors', $decoded['error']);
    }

    /**
     * PM-RIDER-03 (PM3-SRC-02 closure completion, 2027-01-01): the JSON arm
     * of the failure-mask family. The index surface's 503 recipe had been
     * remediated at PM3-SRC-02 while `suggest` still caught
     * InvalidSearchTerm only — a DB failure in suggest was a framework
     * 500 with no module-controlled envelope. The failure is injected at
     * the same query seam as the index lane above (a throwing suggest
     * double in the service registry, restored in finally).
     */
    public function testASuggestInfrastructureFailureAnswers503WithoutLeakingSql(): void
    {
        $this->stageProduct(1, 'Grotesk Sans');

        $shared   = new \ReflectionProperty(\Modules\Search\Config\Services::class, 'shared');
        $original = $shared->getValue();

        $shared->setValue(null, ['searchQuery' => new class implements \Modules\Search\Application\Contracts\SearchQueryInterface {
            public function search(\Modules\Search\Domain\ValueObjects\SearchCriteria $criteria): \Common\Pagination\PageResult
            {
                return new \Common\Pagination\PageResult([], 1, 20, 0);
            }

            public function suggest(string $rawTerm, int $limit = 5): array
            {
                throw new \RuntimeException("SQLSTATE[42S22]: Unknown column 'font_families.family_name' in 'where clause'");
            }
        }]);

        try {
            $result = $this->get('search/suggest?q=Grotesk');
        } finally {
            $shared->setValue(null, $original);
        }

        $result->assertStatus(503);

        $decoded = json_decode((string) $result->getJSON(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('SEARCH_UNAVAILABLE', $decoded['error']['code']);
        $this->assertStringNotContainsString('SQLSTATE', (string) $result->getJSON());
        $this->assertStringNotContainsString('family_name', (string) $result->getJSON());
    }

    // ----------------------------------------------------------------
    // Helpers
    // ----------------------------------------------------------------
    // PM3-SRC-02: an infrastructure failure is a 5xx, not a 200
    // ----------------------------------------------------------------

    /**
     * PM3-SRC-02 (PM-AUD-03, 2026-12-28): the controller's catch-all rendered
     * "Search is temporarily unavailable" with the default 200 — so a real
     * outage (PM3-SRC-01's error 1054 on every term-carrying production
     * search) was invisible to clients, caches and status-code monitoring.
     * The failure is injected at the module's query seam (a throwing double
     * swapped into the service registry for the duration of the request and
     * restored in finally) — the real-engine failure itself is
     * SearchTermMatchingMySqlTest's business, and dropping a real table from
     * under the shared schema would poison every later lane.
     */
    public function testAnInfrastructureFailureAnswers503WithoutLeakingSql(): void
    {
        $this->stageProduct(1, 'Grotesk Sans');

        $shared   = new \ReflectionProperty(\Modules\Search\Config\Services::class, 'shared');
        $original = $shared->getValue();

        $shared->setValue(null, ['searchQuery' => new class implements \Modules\Search\Application\Contracts\SearchQueryInterface {
            public function search(\Modules\Search\Domain\ValueObjects\SearchCriteria $criteria): \Common\Pagination\PageResult
            {
                throw new \RuntimeException("SQLSTATE[42S22]: Unknown column 'font_families.family_name' in 'where clause'");
            }

            public function suggest(string $rawTerm, int $limit = 5): array
            {
                return [];
            }
        }]);

        try {
            $result = $this->get('search?q=grotesk');
        } finally {
            $shared->setValue(null, $original);
        }

        $result->assertStatus(503);
        $result->assertSee('temporarily unavailable');
        $result->assertDontSee('SQLSTATE');
        $result->assertDontSee('font_metadata');
    }

    // ----------------------------------------------------------------

    /**
     * @param array<string, mixed> $overrides
     */
    private function stageProduct(int $id, string $displayName, string $status = 'published', array $overrides = []): void
    {
        SearchTestDatabase::product($id, array_merge([
            'display_name' => $displayName,
            'slug'          => sprintf('font-%d', $id),
            'status'        => $status,
        ], $overrides));
    }
}
