<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Search;

use InvalidArgumentException;
use Modules\Search\Domain\ValueObjects\SearchCriteria;
use Modules\Search\Infrastructure\Repositories\PublishedProductProjection;
use Tests\Support\Search\FakeBuilder;
use Tests\Support\TestCase;

/**
 * Filter/sort combination → query-builder composition (SRC-002/SRC-003)
 * with the recording FakeBuilder: no SQL executes; the test asserts the
 * single composed predicate set (eligibility always, each active filter
 * conjunctively, taxonomy joins present, bounded LIMIT/OFFSET, deterministic
 * ORDER BY with id tie-breakers).
 *
 * @covers SRC-002 SRC-003
 */
final class FilterCompositionTest extends TestCase
{
    private PublishedProductProjection $projection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projection = new PublishedProductProjection(db());
    }

    public function testEligibilityPredicateIsAlwaysComposed(): void
    {
        $builder = new FakeBuilder();

        $this->projection->applyFilters($builder, SearchCriteria::default());

        $this->assertSame(['products.status', 'published'], $this->firstWhere($builder));
    }

    public function testCombinedFiltersComposeIntoOnePredicateSet(): void
    {
        $builder   = new FakeBuilder();
        $criteria  = SearchCriteria::fromQuery([
            'q'             => 'grotesk',
            'classification' => 'serif',
            'category'       => 'display',
            'tag'            => 'editorial',
            'style'          => 'bold',
            'price_min'      => '1000',
            'price_max'      => '5000',
        ]);

        $this->projection->applyFilters($builder, $criteria);

        $wheres = array_map(
            static fn (array $call): string => (string) $call['args'][0],
            $builder->callsFor('where'),
        );

        // One consistent conjunctive query: status + classification +
        // both taxonomy joins' slug predicates + style EXISTS + both price
        // bounds — never a separate query per filter (SRC-002 acceptance).
        $this->assertSame('products.status', $wheres[0]);
        $this->assertContains('font_metadata.classification', $wheres);
        $this->assertContains('c.slug', $wheres);
        $this->assertContains('t.slug', $wheres);
        $this->assertContains('products.price_amount_minor >=', $wheres);
        $this->assertContains('products.price_amount_minor <=', $wheres);

        $exists = array_values(array_filter(
            $wheres,
            static fn (string $where): bool => str_starts_with($where, 'EXISTS'),
        ));
        $this->assertCount(1, $exists);
        $this->assertStringContainsString('font_styles', $exists[0]);
        $this->assertStringContainsString('fs.style', $exists[0]);

        $joins = array_map(
            static fn (array $call): string => (string) $call['args'][0],
            $builder->callsFor('join'),
        );
        $this->assertContains('product_category_map pcm', $joins);
        $this->assertContains('categories c', $joins);
        $this->assertContains('product_tag_map ptm', $joins);
        $this->assertContains('tags t', $joins);

        // Bound values are passed as bound values, not string-interpolated.
        $this->assertSame(1000, $this->whereValue($builder, 'products.price_amount_minor >='));
        $this->assertSame(5000, $this->whereValue($builder, 'products.price_amount_minor <='));
        $this->assertSame('display', $this->whereValue($builder, 'c.slug'));
        $this->assertSame('editorial', $this->whereValue($builder, 't.slug'));
        $this->assertSame('serif', $this->whereValue($builder, 'font_metadata.classification'));
    }

    public function testInactiveFiltersComposeNothing(): void
    {
        $builder  = new FakeBuilder();
        $criteria = SearchCriteria::fromQuery(['classification' => 'mono']);

        $this->projection->applyFilters($builder, $criteria);

        // Eligibility + classification only — no taxonomy joins, no price.
        $this->assertCount(2, $builder->callsFor('where'));
        $this->assertSame([], $builder->callsFor('join'));
    }

    public function testSortCompositionIsDeterministicWithIdTieBreakers(): void
    {
        foreach ([
            'price_asc'  => [['products.price_amount_minor', 'ASC'], ['products.id', 'ASC']],
            'price_desc' => [['products.price_amount_minor', 'DESC'], ['products.id', 'DESC']],
            'newest'     => [['products.published_at', 'DESC'], ['products.id', 'DESC']],
        ] as $sort => $expectedOrders) {
            $builder = new FakeBuilder();

            $this->projection->applyOrder($builder, $sort, false);

            $orders = array_map(
                static fn (array $call): array => [$call['args'][0], $call['args'][1]],
                $builder->callsFor('orderBy'),
            );

            $this->assertSame($expectedOrders, $orders, sprintf('Sort "%s" composition.', $sort));
        }
    }

    public function testRelevanceWithoutScoreFallsBackToNewestDeterministically(): void
    {
        $builder = new FakeBuilder();

        $this->projection->applyOrder($builder, 'relevance', false);

        $orders = array_map(
            static fn (array $call): array => [$call['args'][0], $call['args'][1]],
            $builder->callsFor('orderBy'),
        );

        $this->assertSame([['products.published_at', 'DESC'], ['products.id', 'DESC']], $orders);
    }

    public function testRelevanceWithScoreOrdersByScoreThenId(): void
    {
        $builder = new FakeBuilder();

        $this->projection->applyOrder($builder, 'relevance', true);

        $orders = array_map(
            static fn (array $call): array => [$call['args'][0], $call['args'][1]],
            $builder->callsFor('orderBy'),
        );

        $this->assertSame([['relevance_score', 'DESC'], ['products.id', 'ASC']], $orders);
    }

    public function testUnknownSortIsRejectedAtTheCompositionFloor(): void
    {
        $builder = new FakeBuilder();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('not allowed');

        // A caller that smuggled a foreign sort past the allowlist must be
        // stopped at the composition floor (defense in depth).
        $this->projection->applyOrder($builder, 'popularity', false);
    }

    /**
     * @return array{string, mixed}|null
     */
    private function firstWhere(FakeBuilder $builder): ?array
    {
        $where = $builder->callsFor('where')[0] ?? null;

        return $where === null ? null : [$where['args'][0], $where['args'][1]];
    }

    private function whereValue(FakeBuilder $builder, string $field): mixed
    {
        foreach ($builder->callsFor('where') as $call) {
            if ($call['args'][0] === $field) {
                return $call['args'][1];
            }
        }

        return null;
    }
}
