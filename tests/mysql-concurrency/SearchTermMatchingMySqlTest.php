<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Modules\Search\Infrastructure\DatabaseProvider as SearchDatabaseProvider;
use Modules\Search\Domain\ValueObjects\SearchCriteria;
use Modules\Search\Domain\ValueObjects\SearchTerm;
use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * PM3-REM-01 (PM-AUD-03 finding PM3-SRC-01, 2026-12-28): the Search
 * module's MySQL branch had ZERO real-SQL tests — the SQLite lane takes the
 * LIKE fallback (correctly aliased), the FULLTEXT branch was asserted only
 * through FakeBuilder arg recording, and the family fragment's CONTENT was
 * never inspected. An unaliased `font_families.family_name` therefore
 * shipped and answered MySQL error 1054 on EVERY term-carrying search,
 * swallowed by the controller as "Search is temporarily unavailable"
 * (HTTP 200). This lane is the real-engine instrument: it executes the
 * adapter's SQL against the migrated MySQL schema.
 *
 * ENV-GATED like the whole lane (FONTMARKET_MYSQL_*); without it the lane
 * skips — SQLite runs execute a different predicate and are NOT evidence
 * for this branch.
 *
 * @covers PM3-SRC-01
 */
final class SearchTermMatchingMySqlTest extends MysqlConcurrencyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    public function testATermCarryingSearchExecutesOnMysqlAndReturnsPublishedMatchesOnly(): void
    {
        [$publishedId, $suspendedId] = $this->stageFamilyWithPublishedAndSuspendedProducts();

        $result = SearchDatabaseProvider::searchAdapter()->search(SearchCriteria::fromQuery(['q' => 'Serif']));

        $this->assertGreaterThanOrEqual(1, $result->total, 'A term-carrying search must answer on MySQL, never die at query resolution.');
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $result->items);

        $this->assertContains($publishedId, $ids, 'The published product matches its display_name through the FULLTEXT branch.');
        $this->assertNotContains($suspendedId, $ids, 'SRC-001: the suspended sibling never surfaces, on the MySQL branch too.');
    }

    public function testAFamilyNameOnlyTermMatchesThroughTheFamilyFragment(): void
    {
        [$publishedId] = $this->stageFamilyWithPublishedAndSuspendedProducts();

        // The term appears ONLY in font_families.family_name — the products
        // FULLTEXT index cannot match it; only the family fragment can.
        $result = SearchDatabaseProvider::searchAdapter()->search(SearchCriteria::fromQuery(['q' => 'Zephyrline']));

        $ids = array_map(static fn (array $row): int => (int) $row['id'], $result->items);

        $this->assertContains($publishedId, $ids, 'SRC-001 "by family": the family fragment must match, not merely parse.');
    }

    public function testTheNoTermListingAndSuggestionsStayIntact(): void
    {
        [$publishedId, $suspendedId] = $this->stageFamilyWithPublishedAndSuspendedProducts();

        $listing = SearchDatabaseProvider::searchAdapter()->search(SearchCriteria::fromQuery(['q' => '']));

        $this->assertSame(1, $listing->total, 'The filter-only listing returns the published product alone.');
        $this->assertSame($publishedId, (int) $listing->items[0]['id']);

        $suggestions = SearchDatabaseProvider::searchAdapter()->suggest(SearchTerm::fromUserInputOrNull('Serif') ?? SearchTerm::fromUserInput('x'), 5);
        $slugs       = array_map(static fn (array $row): string => (string) $row['slug'], $suggestions);

        $this->assertContains('serif-surveyor', $slugs);
        $this->assertNotContains('serif-surveyor-suspended', $slugs);
    }

    /**
     * One family ("Zephyrline"), two products whose display_name carries the
     * term: one published, one suspended.
     *
     * @return array{0: int, 1: int}
     */
    private function stageFamilyWithPublishedAndSuspendedProducts(): array
    {
        $now = date('Y-m-d H:i:s');

        db()->table('users')->insert(['username' => 'srch-' . substr(uniqid('', true), 0, 23)]);
        $creatorId = (int) db()->insertID();

        db()->table('font_families')->insert([
            'family_name' => 'Zephyrline',
            'foundry'     => 'Aster Foundry',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        // One product per family (products.font_family_id is UNIQUE): the
        // suspended sibling needs its own family carrying the same term.
        $familyId = (int) db()->insertID();

        db()->table('products')->insert([
            'creator_id'         => $creatorId,
            'font_family_id'     => $familyId,
            'slug'               => 'serif-surveyor',
            'display_name'       => 'Serif Surveyor',
            'short_description'  => 'A serif family for editorial work.',
            'full_description'   => 'A serif family for editorial work.',
            'price_amount_minor' => 2500,
            'currency'           => 'USD',
            'status'             => 'published',
            'published_at'       => $now,
            'created_at'         => $now,
            'updated_at'         => $now,
        ]);
        $publishedId = (int) db()->insertID();

        db()->table('font_families')->insert([
            'family_name' => 'Serif Sibling',
            'foundry'     => 'Aster Foundry',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $siblingFamilyId = (int) db()->insertID();

        db()->table('products')->insert([
            'creator_id'         => $creatorId,
            'font_family_id'     => $siblingFamilyId,
            'slug'               => 'serif-surveyor-suspended',
            'display_name'       => 'Serif Surveyor Suspended',
            'short_description'  => 'A suspended sibling.',
            'full_description'   => 'A suspended sibling.',
            'price_amount_minor' => 2500,
            'currency'           => 'USD',
            'status'             => 'suspended',
            'published_at'       => $now,
            'created_at'         => $now,
            'updated_at'         => $now,
        ]);
        $suspendedId = (int) db()->insertID();

        return [$publishedId, $suspendedId];
    }
}
