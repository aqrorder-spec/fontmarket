<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Search;

use Common\Pagination\PageResult;
use Modules\Search\Application\DTO\ProductSearchResult;
use Modules\Search\Application\Queries\SearchProductsQuery;
use Modules\Search\Domain\ValueObjects\SearchCriteria;
use Tests\Support\Search\FixedClock;
use Tests\Support\Search\InMemorySearchAdapter;
use Tests\Support\Search\SpyOutbox;
use Tests\Support\TestCase;

/**
 * Search query service over the in-memory product-rows fake adapter
 * (integration lane per CONVENTIONS.md; "repository fake over in-memory
 * product rows"): published-only eligibility, term matching, filter
 * combinations, bounded pagination, suggestions, and the SRC-004
 * SearchPerformed emission through the outbox spy.
 *
 * @covers SRC-001 SRC-002 SRC-003 SRC-004
 */
final class SearchQueryOverFakeAdapterTest extends TestCase
{
    private InMemorySearchAdapter $adapter;

    private SpyOutbox $outbox;

    private SearchProductsQuery $query;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adapter = new InMemorySearchAdapter([
            ['id' => 1, 'display_name' => 'Grotesk Sans', 'family_name' => 'Grotesk', 'foundry' => 'Foundry One',
             'short_description' => 'A geometric sans family', 'classification' => 'sans', 'status' => 'published',
             'price_amount_minor' => 1900, 'published_at' => '2026-12-01 09:00:00', 'category_slugs' => ['display'],
             'tag_slugs' => ['editorial'], 'styles' => ['bold'], 'slug' => 'grotesk-sans', 'creator_id' => 11],
            ['id' => 2, 'display_name' => 'Serif Classic', 'family_name' => 'Classic', 'foundry' => 'Foundry Two',
             'short_description' => 'A book serif with long descenders', 'classification' => 'serif', 'status' => 'published',
             'price_amount_minor' => 3500, 'published_at' => '2026-12-02 09:00:00', 'category_slugs' => ['text'],
             'tag_slugs' => ['editorial'], 'styles' => ['regular'], 'slug' => 'serif-classic', 'creator_id' => 12],
            ['id' => 3, 'display_name' => 'Mono Code', 'family_name' => 'Code', 'foundry' => 'Foundry One',
             'short_description' => 'A coding mono', 'classification' => 'mono', 'status' => 'published',
             'price_amount_minor' => 1200, 'published_at' => '2026-12-03 09:00:00', 'category_slugs' => ['text'],
             'tag_slugs' => ['coding'], 'styles' => ['regular'], 'slug' => 'mono-code', 'creator_id' => 11],
            ['id' => 4, 'display_name' => 'Draft Grotesk', 'family_name' => 'Grotesk', 'foundry' => 'Foundry One',
             'short_description' => 'A geometric sans family (draft)', 'classification' => 'sans', 'status' => 'draft',
             'price_amount_minor' => 1900, 'published_at' => null, 'category_slugs' => [], 'tag_slugs' => [],
             'styles' => [], 'slug' => 'draft-grotesk', 'creator_id' => 11],
            ['id' => 5, 'display_name' => 'Rejected Serif', 'family_name' => 'Classic', 'foundry' => 'Foundry Two',
             'short_description' => 'Rejected at review', 'classification' => 'serif', 'status' => 'rejected',
             'price_amount_minor' => 900, 'published_at' => null, 'category_slugs' => [], 'tag_slugs' => [],
             'styles' => [], 'slug' => 'rejected-serif', 'creator_id' => 12],
            ['id' => 6, 'display_name' => 'Suspended Mono', 'family_name' => 'Code', 'foundry' => 'Foundry One',
             'short_description' => 'Suspended by moderation', 'classification' => 'mono', 'status' => 'suspended',
             'price_amount_minor' => 900, 'published_at' => '2026-11-01 09:00:00', 'category_slugs' => [], 'tag_slugs' => [],
             'styles' => [], 'slug' => 'suspended-mono', 'creator_id' => 11],
            ['id' => 7, 'display_name' => 'Archived Display', 'family_name' => 'Archive', 'foundry' => 'Foundry Three',
             'short_description' => 'Was published once', 'classification' => 'display', 'status' => 'archived',
             'price_amount_minor' => 900, 'published_at' => '2026-10-01 09:00:00', 'category_slugs' => [], 'tag_slugs' => [],
             'styles' => [], 'slug' => 'archived-display', 'creator_id' => 13],
            ['id' => 8, 'display_name' => 'Submitted Script', 'family_name' => 'Script', 'foundry' => 'Foundry Two',
             'short_description' => 'Awaiting review', 'classification' => 'script', 'status' => 'submitted',
             'price_amount_minor' => 900, 'published_at' => null, 'category_slugs' => [], 'tag_slugs' => [],
             'styles' => [], 'slug' => 'submitted-script', 'creator_id' => 12],
        ]);

        $this->outbox = new SpyOutbox();
        $this->query  = new SearchProductsQuery($this->adapter, $this->outbox, new FixedClock());
    }

    // ----------------------------------------------------------------
    // SRC-001: published + eligible ONLY (never draft/submitted/
    // under_review/changes_requested/rejected/suspended/archived)
    // ----------------------------------------------------------------

    public function testUnpublishedProductsNeverAppearInResults(): void
    {
        $page = $this->query->search(SearchCriteria::default());

        $names = array_map(static fn (ProductSearchResult $result): string => $result->displayName, $page->items);

        $this->assertSame(['Mono Code', 'Serif Classic', 'Grotesk Sans'], $names, 'newest sort, id DESC tie-break');
        $this->assertSame(3, $page->total);
    }

    public function testTermSearchMatchesNameFamilyFoundryAndDescription(): void
    {
        $queries = [
            ['q' => 'Grotesk'],      // display_name / family_name
            ['q' => 'Foundry Two'],   // foundry
            ['q' => 'book serif'],   // short_description
        ];

        foreach ($queries as $query) {
            $page = $this->query->search(SearchCriteria::fromQuery($query));

            $this->assertNotSame(0, $page->total, sprintf('Term "%s" must match.', (string) $query['q']));
        }

        $byFamily = $this->query->search(SearchCriteria::fromQuery(['q' => 'Code']));
        $this->assertSame(1, $byFamily->total, 'family_name match excludes the suspended row (published only).');
    }

    public function testTermSearchMatchesTagSlugsToo(): void
    {
        // SRC-001 "by ... tag": tag text search rides the EXISTS branch in
        // the SQL adapters; the fake mirrors it over the row's tag list.
        $page = $this->query->search(SearchCriteria::fromQuery(['q' => 'coding']));

        $this->assertSame(['Mono Code'], $this->displayNames($page));
    }

    // ----------------------------------------------------------------
    // SRC-002: filter combinations
    // ----------------------------------------------------------------

    public function testCombinedFiltersNarrowConjunctively(): void
    {
        $page = $this->query->search(SearchCriteria::fromQuery([
            'classification' => 'sans',
            'tag'             => 'editorial',
            'price_min'       => '1500',
        ]));

        $this->assertSame(['Grotesk Sans'], $this->displayNames($page));
    }

    public function testPriceRangeBoundsAreInclusive(): void
    {
        $page = $this->query->search(SearchCriteria::fromQuery(['price_min' => '1200', 'price_max' => '1900']));

        // 1200 (Mono Code) and 1900 (Grotesk Sans) inside; 3500 outside.
        $this->assertSame(['Mono Code', 'Grotesk Sans'], $this->displayNames($page));
    }

    public function testStyleAndCategoryFiltersApply(): void
    {
        // Mono Code and Serif Classic are both in the `text` category with
        // a `regular` style; Grotesk Sans is `display`/`bold`.
        $page = $this->query->search(SearchCriteria::fromQuery(['style' => 'regular', 'category' => 'text']));

        $this->assertSame(['Mono Code', 'Serif Classic'], $this->displayNames($page));

        $boldOnly = $this->query->search(SearchCriteria::fromQuery(['style' => 'bold']));

        $this->assertSame(['Grotesk Sans'], $this->displayNames($boldOnly));
    }

    // ----------------------------------------------------------------
    // SRC-003: bounded pagination + deterministic sorts
    // ----------------------------------------------------------------

    public function testPaginationSlicesDeterministically(): void
    {
        $criteria = SearchCriteria::fromQuery(['perPage' => '2', 'page' => '2', 'sort' => 'newest']);

        $first  = $this->query->search(SearchCriteria::fromQuery(['perPage' => '2', 'page' => '1', 'sort' => 'newest']));
        $second = $this->query->search($criteria);

        $this->assertSame(['Mono Code', 'Serif Classic'], $this->displayNames($first));
        $this->assertSame(['Grotesk Sans'], $this->displayNames($second));
        $this->assertSame(3, $second->total);
        $this->assertSame(2, $second->totalPages());
        $this->assertTrue($first->hasNext());
        $this->assertTrue($second->hasPrevious());
        $this->assertFalse($second->hasNext());
    }

    public function testPriceSortsAreDeterministic(): void
    {
        $asc  = $this->query->search(SearchCriteria::fromQuery(['sort' => 'price_asc']));
        $desc = $this->query->search(SearchCriteria::fromQuery(['sort' => 'price_desc']));

        $this->assertSame(['Mono Code', 'Grotesk Sans', 'Serif Classic'], $this->displayNames($asc));
        $this->assertSame(['Serif Classic', 'Grotesk Sans', 'Mono Code'], $this->displayNames($desc));
    }

    // ----------------------------------------------------------------
    // Suggestions
    // ----------------------------------------------------------------

    public function testSuggestMatchesPublishedPrefixesOnly(): void
    {
        $this->adapter->addProduct([
            'id' => 9, 'display_name' => 'Grotesk Draft', 'status' => 'draft',
            'published_at' => null, 'slug' => 'grotesk-draft',
        ]);

        $suggestions = $this->query->suggest('Grotesk', 10);

        $this->assertCount(1, $suggestions);
        $this->assertSame('Grotesk Sans', $suggestions[0]->text);
        $this->assertSame('grotesk-sans', $suggestions[0]->slug);
    }

    public function testSuggestBlankTermReturnsEmptyList(): void
    {
        $this->assertSame([], $this->query->suggest('   '));
    }

    // ----------------------------------------------------------------
    // SRC-004: SearchPerformed emission (outbox spy)
    // ----------------------------------------------------------------

    public function testEverySearchEmitsSearchPerformed(): void
    {
        $this->query->search(SearchCriteria::fromQuery(['q' => 'grotesk']));

        $this->assertSame(['catalog.search_performed'], $this->outbox->eventNames());
    }

    public function testEmittedEventCarriesPiiSafeAggregatedPayload(): void
    {
        $page = $this->query->search(SearchCriteria::fromQuery([
            'q' => 'grotesk',
            'classification' => 'sans',
        ]));

        $event  = $this->outbox->events[0];
        $payload = $event->payload();

        $this->assertSame(1, $payload['result_count']);
        $this->assertFalse($payload['zero_results']);
        $this->assertSame('relevance', $payload['sort']);
        $this->assertSame(['classification' => 'sans'], $payload['filters']);
        $this->assertSame(16, strlen((string) $payload['term_hash']));

        $serialized = json_encode($payload, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('grotesk', $serialized, 'Raw term must never be stored by default.');
    }

    public function testZeroResultSearchesEmitAnalyticsFacts(): void
    {
        $page = $this->query->search(SearchCriteria::fromQuery(['q' => 'nonexistent-font-name']));

        $this->assertSame(0, $page->total);
        $this->assertTrue($this->outbox->events[0]->payload()['zero_results']);
    }

    public function testSuggestDoesNotEmitAnalyticsEvents(): void
    {
        $this->query->suggest('Grotesk');

        $this->assertSame([], $this->outbox->events);
    }

    /**
     * @param PageResult<ProductSearchResult> $page
     *
     * @return list<string>
     */
    private function displayNames(PageResult $page): array
    {
        return array_map(
            static fn (ProductSearchResult $result): string => $result->displayName,
            $page->items,
        );
    }
}
