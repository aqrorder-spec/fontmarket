<?php

declare(strict_types=1);

namespace Modules\Search\Application\Contracts;

use Common\Pagination\PageResult;
use Modules\Search\Application\DTO\ProductSearchResult;
use Modules\Search\Application\DTO\SearchSuggestion;
use Modules\Search\Domain\ValueObjects\SearchCriteria;

/**
 * Cross-module search read contract (PRD §8.3; REA-MAP module inventory row 5
 * exposes "SearchQuery"). Consumers resolve the implementation via
 * `service('searchQuery')` or Modules\Search\Config\Services::searchQuery().
 *
 * Read-only public storefront surface: every call enforces the
 * CATALOG_PUBLIC_READ permission semantics (guests pass; deny-by-default
 * stays meaningful for future non-public search scopes).
 *
 * Kept intentionally small and frozen-shaped: adding methods later is
 * backward-compatible; changing these signatures is not.
 *
 * @covers SRC-001 SRC-002 SRC-003
 */
interface SearchQueryInterface
{
    /**
     * Search published+eligible products by term and/or filters with bounded,
     * sorted, deterministic pagination. Raw search input is NOT accepted here:
     * callers build a SearchCriteria (which sanitizes/validates).
     *
     * @return PageResult<ProductSearchResult>
     */
    public function search(SearchCriteria $criteria): PageResult;

    /**
     * Prefix suggestions for the storefront search box (published products
     * only). Blank input returns an empty list.
     *
     * @return list<SearchSuggestion>
     */
    public function suggest(string $rawTerm, int $limit = 5): array;
}
