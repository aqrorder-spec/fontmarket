<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Contracts;

use Modules\Catalog\Domain\Entities\Category;
use Modules\Catalog\Domain\Entities\Tag;
use Modules\Catalog\Domain\Enums\TaxonomyType;

/**
 * Taxonomy persistence contract (CAT-003: categories + tags lookup tables,
 * admin-managed; only active values are offered by filters and accepted on
 * product assignment).
 *
 * Both kinds share the shape (slug/name/is_active), so one repository drives
 * both tables through the TaxonomyType discriminator; map tables
 * (product_category_map / product_tag_map) are owned here as well.
 *
 * Implementations: Modules\Catalog\Infrastructure\Repositories\TaxonomyRepository.
 */
interface TaxonomyRepositoryInterface
{
    /** Insert a new category/tag row; returns the new id. */
    public function insert(TaxonomyType $type, Category|Tag $value): int;

    /** Persist an admin update (name/is_active — rows are never deleted). */
    public function update(TaxonomyType $type, Category|Tag $value): void;

    /** Find one taxonomy value by id; null when absent. */
    public function findById(TaxonomyType $type, int $id): Category|Tag|null;

    /** Find one taxonomy value by slug; null when absent. */
    public function findBySlug(TaxonomyType $type, string $slug): Category|Tag|null;

    /** True when another value of this kind already uses the slug. */
    public function slugExists(TaxonomyType $type, string $slug, ?int $ignoreId = null): bool;

    /**
     * Listing for filters/forms: active values only by default (CAT-003
     * acceptance); includeInactive adds deactivated rows for the admin
     * surface.
     *
     * @return list<Category>|list<Tag>
     */
    public function list(TaxonomyType $type, bool $includeInactive = false): array;

    /**
     * Validate an id list against ACTIVE values (CAT-003: assignment only
     * accepts valid/active values). Returns the de-duplicated valid id
     * subset; callers reject when it differs from the input.
     *
     * @param list<int> $ids
     *
     * @return list<int>
     */
    public function activeIds(TaxonomyType $type, array $ids): array;

    /**
     * Replace the product's mappings with the validated id sets (inside the
     * caller's transaction).
     *
     * @param list<int> $categoryIds
     * @param list<int> $tagIds
     */
    public function assignToProduct(int $productId, array $categoryIds, array $tagIds): void;

    /**
     * Category rows currently mapped to a product (id/slug/name).
     *
     * @return list<array<string, mixed>>
     */
    public function categoriesForProduct(int $productId): array;

    /**
     * Tag rows currently mapped to a product (id/slug/name).
     *
     * @return list<array<string, mixed>>
     */
    public function tagsForProduct(int $productId): array;
}
