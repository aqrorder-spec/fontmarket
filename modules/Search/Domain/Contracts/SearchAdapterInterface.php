<?php

declare(strict_types=1);

namespace Modules\Search\Domain\Contracts;

use Common\Pagination\PageResult;
use Modules\Search\Domain\ValueObjects\SearchCriteria;
use Modules\Search\Domain\ValueObjects\SearchTerm;

/**
 * Engine adapter seam for search & discovery (SRC-005, MAY).
 *
 * The domain/application query surface (SearchProductsQuery, the exposed
 * SearchQueryInterface contract) talks ONLY to this port; the concrete
 * engine is swappable — MySQL FULLTEXT today (ADR-0009; DEC-018 default),
 * Meilisearch/OpenSearch/Elastic later — without touching the Catalog
 * module's contract (PRD §6.4 SRC-005 acceptance) or this module's
 * query contract.
 *
 * ADR-0009 additionally names an indexing-side port (`SearchIndexingPort`)
 * for the eventual engine; that port materializes together with a real
 * engine (indexing driven by Catalog domain events, eventual consistency
 * per PRD §15.3). Until then the projection is a live read of the Catalog
 * tables and refreshProjection() is an explicit no-op marker (see
 * MySqlFulltextSearchAdapter).
 *
 * Implementations MUST:
 *  - return only published + eligible products (SRC-001 acceptance);
 *  - combine all filters into one consistent, indexed query (SRC-002);
 *  - produce a deterministic order with a stable id tie-breaker and
 *    bounded pagination (SRC-003; Common\Pagination).
 *
 * @covers SRC-005
 */
interface SearchAdapterInterface
{
    /**
     * Run a search. The returned page carries RAW projection row arrays
     * (explicit column projection; the application query maps them to
     * ProductSearchResult DTOs).
     *
     * @return PageResult<array<string, mixed>>
     */
    public function search(SearchCriteria $criteria): PageResult;

    /**
     * Prefix suggestions for the storefront search box (name-completion only;
     * no typo tolerance in the MVP — that is an engine capability).
     *
     * @return list<array<string, mixed>> raw projection rows
     */
    public function suggest(SearchTerm $term, int $limit): array;

    /**
     * Projection refresh marker invoked by the Catalog domain-event
     * subscription (catalog.product_published) registered in
     * Modules\Search\Config\Services::register().
     *
     * For the MVP MySQL adapter the "index" is the live Catalog table state,
     * so this is a documented no-op; a dedicated engine adapter turns it
     * into re-index/invalidation work. Implementations must never write to
     * Catalog-owned tables (PRD §8.3).
     */
    public function refreshProjection(int $productId): void;
}
