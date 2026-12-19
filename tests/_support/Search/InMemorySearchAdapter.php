<?php

declare(strict_types=1);

namespace Tests\Support\Search;

use Common\Pagination\PageResult;
use Modules\Search\Domain\Contracts\SearchAdapterInterface;
use Modules\Search\Domain\ValueObjects\SearchCriteria;
use Modules\Search\Domain\ValueObjects\SearchTerm;

/**
 * In-memory SearchAdapterInterface fake over staged product rows
 * (integration-lane "repository fake over in-memory product rows").
 *
 * Mirrors the MySqlFulltextSearchAdapter CONTRACT semantics so the
 * application query (SearchProductsQuery) is exercised without a
 * database: published-only eligibility, conjunctive filters, term
 * contains-matching over the four searchable text columns, allowlisted
 * sorts with a deterministic id tie-breaker, bounded pagination, prefix
 * suggestions, and a recording refreshProjection marker.
 *
 * Rows carry the SQL projection columns plus taxonomy membership lists:
 * category_slugs / tag_slugs / styles.
 */
final class InMemorySearchAdapter implements SearchAdapterInterface
{
    /** @var list<array<string, mixed>> */
    private array $rows = [];

    /** @var list<int> product ids passed to refreshProjection (marker audit) */
    public array $refreshedProductIds = [];

    /**
     * @param list<array<string, mixed>> $rows
     */
    public function __construct(array $rows = [])
    {
        foreach ($rows as $row) {
            $this->rows[] = self::normalize($row);
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    public function addProduct(array $row): void
    {
        $this->rows[] = self::normalize($row);
    }

    /**
     * @return PageResult<array<string, mixed>>
     */
    public function search(SearchCriteria $criteria): PageResult
    {
        $matched = array_values(array_filter(
            $this->rows,
            fn (array $row): bool => $this->matches($row, $criteria),
        ));

        $matched = $this->sortRows($matched, $criteria);

        $pageRequest = $criteria->page();
        $pageRows    = array_slice($matched, $pageRequest->offset(), $pageRequest->perPage);

        return new PageResult($pageRows, $pageRequest->page, $pageRequest->perPage, count($matched));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function suggest(SearchTerm $term, int $limit): array
    {
        $needle = mb_strtolower($term->value(), 'UTF-8');

        $matched = array_values(array_filter(
            $this->rows,
            static fn (array $row): bool => $row['status'] === 'published'
                && str_starts_with(mb_strtolower((string) $row['display_name'], 'UTF-8'), $needle),
        ));

        usort($matched, static fn (array $a, array $b): int => [$b['published_at'], $b['id']] <=> [$a['published_at'], $a['id']]);

        return array_slice($matched, 0, $limit);
    }

    public function refreshProjection(int $productId): void
    {
        $this->refreshedProductIds[] = $productId;
    }

    /**
     * Conjunctive matching: eligibility + every active filter + term.
     *
     * @param array<string, mixed> $row
     */
    private function matches(array $row, SearchCriteria $criteria): bool
    {
        if ($row['status'] !== 'published') {
            return false;
        }

        $filters = $criteria->filters();

        if ($filters->classification !== null && $row['classification'] !== $filters->classification) {
            return false;
        }

        if ($filters->categorySlug !== null && ! in_array($filters->categorySlug, $row['category_slugs'], true)) {
            return false;
        }

        if ($filters->tagSlug !== null && ! in_array($filters->tagSlug, $row['tag_slugs'], true)) {
            return false;
        }

        if ($filters->styleDescriptor !== null && ! in_array($filters->styleDescriptor, $row['styles'], true)) {
            return false;
        }

        if ($filters->priceMinMinor !== null && (int) $row['price_amount_minor'] < $filters->priceMinMinor) {
            return false;
        }

        if ($filters->priceMaxMinor !== null && (int) $row['price_amount_minor'] > $filters->priceMaxMinor) {
            return false;
        }

        $term = $criteria->term();

        if ($term === null) {
            return true;
        }

        $needle = mb_strtolower($term->value(), 'UTF-8');

        foreach (['display_name', 'family_name', 'foundry', 'short_description'] as $column) {
            if (str_contains(mb_strtolower((string) $row[$column], 'UTF-8'), $needle)) {
                return true;
            }
        }

        // Tag text search mirrors the adapter's EXISTS ... LIKE branch over
        // tag names (SRC-001 "by ... tag").
        foreach ($row['tag_slugs'] as $tagSlug) {
            if (str_contains(mb_strtolower((string) $tagSlug, 'UTF-8'), $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function sortRows(array $rows, SearchCriteria $criteria): array
    {
        $sort = $criteria->page()->sort;

        $relevanceScore = static function (array $row) use ($criteria): int {
            $term = $criteria->term();

            if ($term === null) {
                return 0;
            }

            $needle = mb_strtolower($term->value(), 'UTF-8');

            return (str_contains(mb_strtolower((string) $row['display_name'], 'UTF-8'), $needle) ? 2 : 0)
                + (str_contains(mb_strtolower((string) $row['family_name'], 'UTF-8'), $needle) ? 1 : 0);
        };

        usort($rows, static function (array $a, array $b) use ($sort, $relevanceScore, $criteria): int {
            return match ($sort) {
                // Relevance: score DESC with an ASC id tie-breaker (the
                // SQL adapter's relevance_score DESC, products.id ASC).
                // WITHOUT a term the score is meaningless — the SQL adapter
                // documents a deterministic newest fallback (applyOrder),
                // which this fake mirrors (id DESC tie-break).
                SearchCriteria::SORT_RELEVANCE  => $criteria->term() === null
                    ? [$b['published_at'], $b['id']] <=> [$a['published_at'], $a['id']]
                    : [$relevanceScore($b), $a['id']] <=> [$relevanceScore($a), $b['id']],
                SearchCriteria::SORT_PRICE_ASC  => [$a['price_amount_minor'], $a['id']] <=> [$b['price_amount_minor'], $b['id']],
                SearchCriteria::SORT_PRICE_DESC => [$b['price_amount_minor'], $b['id']] <=> [$a['price_amount_minor'], $a['id']],
                default => [$b['published_at'], $b['id']] <=> [$a['published_at'], $a['id']],
            };
        });

        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function normalize(array $row): array
    {
        return array_merge([
            'id'                => 0,
            'creator_id'        => 0,
            'slug'              => '',
            'display_name'      => '',
            'family_name'       => '',
            'foundry'           => '',
            'short_description' => '',
            'classification'    => null,
            'status'            => 'draft',
            'price_amount_minor'      => 0,
            'currency'          => 'USD',
            'published_at'      => null,
            'category_slugs'    => [],
            'tag_slugs'         => [],
            'styles'            => [],
        ], $row);
    }
}
