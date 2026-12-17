<?php

declare(strict_types=1);

namespace Modules\Search\Domain\ValueObjects;

use Common\Pagination\PageRequest;
use Modules\Search\Domain\Exceptions\InvalidSearchFilter;
use Modules\Search\Domain\Exceptions\InvalidSearchTerm;

/**
 * Complete search request: term + filters + bounded, sorted pagination
 * (SRC-001/002/003).
 *
 * Sort allowlist (SRC-003, exhaustive): relevance (default), price_asc,
 * price_desc, newest. Anything else is rejected — the sort allowlist is
 * validated twice (here via Common\Pagination\PageRequest, and again in
 * the projection's order mapping) per CONVENTIONS/PRD §27.2 rule 7.
 *
 * Query-string contract (documented in Config/Routes.php):
 *   q, classification, category, tag, style, price_min, price_max,
 *   sort, page, perPage.
 *
 * @covers SRC-001 SRC-002 SRC-003
 */
final class SearchCriteria
{
    public const SORT_RELEVANCE = 'relevance';
    public const SORT_PRICE_ASC = 'price_asc';
    public const SORT_PRICE_DESC = 'price_desc';
    public const SORT_NEWEST = 'newest';

    /** Exhaustive sort allowlist — additions are a product decision, not a code change. */
    public const SORTS = [
        self::SORT_RELEVANCE,
        self::SORT_PRICE_ASC,
        self::SORT_PRICE_DESC,
        self::SORT_NEWEST,
    ];

    public const DEFAULT_SORT = self::SORT_RELEVANCE;

    private function __construct(
        private readonly ?SearchTerm $term,
        private readonly SearchFilters $filters,
        private readonly PageRequest $page,
    ) {
    }

    /**
     * @param array<string, mixed> $query
     *
     * @throws InvalidSearchTerm   when the term is present but malformed/overlong
     * @throws InvalidSearchFilter when filter values are malformed
     * @throws \InvalidArgumentException when sort is outside the allowlist
     *                                    (from Common\Pagination\PageRequest)
     */
    public static function fromQuery(array $query): self
    {
        $rawTerm = trim((string) ($query['q'] ?? ''));
        $term    = SearchTerm::fromUserInputOrNull($rawTerm);

        return new self(
            $term,
            SearchFilters::fromUserInput($query),
            PageRequest::fromQuery($query, self::SORTS, self::DEFAULT_SORT),
        );
    }

    /** Default criteria: no term, no filters, first page, default sort. */
    public static function default(): self
    {
        return new self(null, SearchFilters::fromUserInput([]), PageRequest::fromQuery([], self::SORTS, self::DEFAULT_SORT));
    }

    public function term(): ?SearchTerm
    {
        return $this->term;
    }

    public function filters(): SearchFilters
    {
        return $this->filters;
    }

    public function page(): PageRequest
    {
        return $this->page;
    }

    /** True when the request carries a term or any filter (vs. a bare listing). */
    public function hasUserConstraints(): bool
    {
        return $this->term !== null || ! $this->filters->isEmpty();
    }
}
