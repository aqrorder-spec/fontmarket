<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\Queries;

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
        return array_map(
            static fn ($category): array => $category->toArray(),
            $this->taxonomy->list(TaxonomyType::CATEGORY),
        );
    }

    /**
     * Active tags for filters/forms.
     *
     * @return list<array<string, mixed>>
     */
    public function listActiveTags(): array
    {
        return array_map(
            static fn ($tag): array => $tag->toArray(),
            $this->taxonomy->list(TaxonomyType::TAG),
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
