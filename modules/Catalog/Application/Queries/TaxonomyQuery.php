<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\Queries;

use Common\Cache\CacheAside;
use Common\Cache\CacheNamespaces;
use Modules\Catalog\Domain\Contracts\TaxonomyRepositoryInterface;
use Modules\Catalog\Domain\Enums\TaxonomyType;

/**
 * Read side over the taxonomy (CAT-003): active values feed the public
 * filters and the creator product form; the admin surface additionally
 * lists deactivated values (rows are never deleted).
 *
 * Read-only; no authorization gate — callers own their surface semantics
 * (public filter vs. CATALOG_TAXONOMY_MANAGE admin listing).
 *
 * Phase-6 cache-aside (PRD §15.2 "category tree" + "stable product
 * taxonomy/facets"): the two ACTIVE lists are cached under
 * catalog.taxonomy — the taxonomy write use cases bump the namespace
 * after commit. The admin listing is deliberately NOT cached (it is
 * the curation surface itself and must see fresh rows).
 *
 * @covers CAT-003
 */
final class TaxonomyQuery
{
    public function __construct(private readonly TaxonomyRepositoryInterface $taxonomy)
    {
    }

    /**
     * Active categories for filters/forms (CAT-003 acceptance: filters
     * only ever show valid/active values).
     *
     * @return list<array<string, mixed>>
     */
    public function listActiveCategories(): array
    {
        // Cache hit lane returns the stored ViewModel rows verbatim.
        return CacheAside::remember(
            CacheNamespaces::CATALOG_TAXONOMY,
            'categories.active',
            fn (): array => array_map(
                static fn ($category): array => $category->toArray(),
                $this->taxonomy->list(TaxonomyType::CATEGORY),
            ),
        );
    }

    /**
     * Active tags for filters/forms.
     *
     * @return list<array<string, mixed>>
     */
    public function listActiveTags(): array
    {
        return CacheAside::remember(
            CacheNamespaces::CATALOG_TAXONOMY,
            'tags.active',
            fn (): array => array_map(
                static fn ($tag): array => $tag->toArray(),
                $this->taxonomy->list(TaxonomyType::TAG),
            ),
        );
    }

    /**
     * Admin listing (categories + tags, optionally including deactivated).
     *
     * @return array{categories: list<array<string, mixed>>, tags: list<array<string, mixed>>}
     */
    public function listForAdmin(bool $includeInactive = false): array
    {
        return [
            'categories' => array_map(
                static fn ($category): array => $category->toArray(),
                $this->taxonomy->list(TaxonomyType::CATEGORY, $includeInactive),
            ),
            'tags' => array_map(
                static fn ($tag): array => $tag->toArray(),
                $this->taxonomy->list(TaxonomyType::TAG, $includeInactive),
            ),
        ];
    }
}
