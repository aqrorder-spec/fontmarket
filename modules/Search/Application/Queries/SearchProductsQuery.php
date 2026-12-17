<?php

declare(strict_types=1);

namespace Modules\Search\Application\Queries;

use Common\Authorization\Permissions;
use Common\Contracts\OutboxInterface;
use Common\Log\CorrelationId;
use Common\Pagination\PageResult;
use Common\Time\Clock;
use Modules\Search\Application\Contracts\SearchQueryInterface;
use Modules\Search\Application\DTO\ProductSearchResult;
use Modules\Search\Application\DTO\SearchSuggestion;
use Modules\Search\Domain\Contracts\SearchAdapterInterface;
use Modules\Search\Domain\Events\SearchPerformed;
use Modules\Search\Domain\ValueObjects\SearchCriteria;
use Modules\Search\Domain\ValueObjects\SearchTerm;
use Throwable;

/**
 * Search application query (SRC-001..004): one adapter call, DTO mapping,
 * and proportional analytics emission.
 *
 * Authorization: the public storefront surface is guarded with exactly the
 * CATALOG_PUBLIC_READ permission semantics (guests pass — ActorContext
 * grants guests that single permission; every role carries it). No further
 * authz — public read by design.
 *
 * Analytics (SRC-004, SHOULD): every executed search emits one
 * `catalog.search_performed` event through the OutboxInterface seam (the
 * documented delivery channel to the future Analytics recorder —
 * ARCHITECTURE.md outbox flow). The payload is PII-safe by construction:
 * truncated term hash always; the raw term only when the deployment opts
 * into sampling (default 0 = never). The emission is best-effort — an
 * analytics failure must never break the search page (read-only path).
 *
 * @covers SRC-001 SRC-002 SRC-003 SRC-004
 */
final class SearchProductsQuery implements SearchQueryInterface
{
    /**
     * Upper bound for suggestions (bounded query surface, PRD §27.2).
     */
    public const MAX_SUGGESTIONS = 10;

    public function __construct(
        private readonly SearchAdapterInterface $adapter,
        private readonly OutboxInterface $outbox,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return PageResult<ProductSearchResult>
     */
    public function search(SearchCriteria $criteria): PageResult
    {
        service('authorizer')->requirePermission(Permissions::CATALOG_PUBLIC_READ);

        $page = $this->adapter->search($criteria);

        $this->emitAnalytics($criteria, $page);

        return new PageResult(
            array_map(
                static fn (array $row): ProductSearchResult => ProductSearchResult::fromRow($row),
                $page->items,
            ),
            $page->page,
            $page->perPage,
            $page->total,
        );
    }

    /**
     * @return list<SearchSuggestion>
     */
    public function suggest(string $rawTerm, int $limit = 5): array
    {
        service('authorizer')->requirePermission(Permissions::CATALOG_PUBLIC_READ);

        $term = SearchTerm::fromUserInputOrNull($rawTerm);

        if ($term === null) {
            return [];
        }

        $bounded = max(1, min($limit, self::MAX_SUGGESTIONS));

        return array_map(
            static fn (array $row): SearchSuggestion => SearchSuggestion::fromRow($row),
            $this->adapter->suggest($term, $bounded),
        );
    }

    /**
     * Best-effort analytics append (SRC-004). Read-path resilience: never
     * let an outbox failure break the search (logged, not thrown).
     */
    private function emitAnalytics(SearchCriteria $criteria, PageResult $page): void
    {
        $term = $criteria->term();

        try {
            $this->outbox->append(new SearchPerformed(
                $term,
                $page->total,
                $page->page,
                $page->perPage,
                $criteria->page()->sort,
                $criteria->filters(),
                service('authorizer')->context()?->userId,
                CorrelationId::current(),
                $this->sampledTerm($term),
                $this->clock->now(),
            ));
        } catch (Throwable $failure) {
            log_message(
                'error',
                '[search] analytics emission failed (search still served): {msg}',
                ['msg' => $failure->getMessage()],
            );
        }
    }

    /**
     * Opt-in raw-term sampling, default OFF (PRD SRC-004: sensitive/PII
     * queries are not stored without need; sampling rate and retention are a
     * product decision — NEEDS_REVIEW, tracked in the module report).
     */
    private function sampledTerm(?SearchTerm $term): ?string
    {
        if ($term === null) {
            return null;
        }

        $rate = (float) env('search.analyticsTermSamplingRate', '0.0');

        if ($rate <= 0.0 || $rate > 1.0) {
            return null;
        }

        return (mt_rand() / mt_getrandmax()) < $rate ? $term->value() : null;
    }
}
