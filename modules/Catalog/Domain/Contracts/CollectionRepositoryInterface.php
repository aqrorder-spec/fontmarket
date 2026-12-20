<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Contracts;

use Modules\Catalog\Domain\Entities\Collection;

/**
 * Curation repository for platform collections (CAT-009).
 *
 * Write path: insert/update/delete + attach/detach (ordered map, position
 * appended at the tail). Read path: visible-only public lookups plus the
 * ONE-statement ordered published-product projection per collection.
 *
 * Attach accepts products in ANY status (pre-curation); the published-only
 * exposure rule ("rekomendasi tidak boleh mengungkap produk yang tidak
 * published") is enforced on the READ side (listPublishedProductCards /
 * publishedProductCounts), never by blocking the write.
 *
 * @covers CAT-009
 */
interface CollectionRepositoryInterface
{
    public function insert(Collection $collection): int;

    public function update(Collection $collection): void;

    public function delete(int $collectionId): void;

    public function findById(int $collectionId): ?Collection;

    /**
     * Public lookup by slug. Hidden collections resolve to null unless
     * $includeHidden is set (admin surfaces only).
     */
    public function findBySlug(string $slug, bool $includeHidden = false): ?Collection;

    public function slugExists(string $slug, ?int $ignoreId = null): bool;

    /**
     * All collections ordered by title (public index: visible only unless
     * $includeHidden — admin surface).
     *
     * @return list<Collection>
     */
    public function list(bool $includeHidden = false): array;

    /**
     * ONE grouped statement: collection_id => count of PUBLISHED products.
     *
     * @return array<int, int>
     */
    public function publishedProductCounts(): array;

    /**
     * Ordered (sort_position ASC, product id ASC) published-product rows in
     * the ProductCard projection shape (id, slug, display_name, family_name,
     * foundry, creator_id, price_amount_minor, currency, published_at) —
     * ONE statement, unpublished attached products silently omitted.
     *
     * @return list<array<string, mixed>>
     */
    public function listPublishedProductCards(int $collectionId): array;

    public function attachProduct(int $collectionId, int $productId): void;

    public function detachProduct(int $collectionId, int $productId): void;

    public function productAttached(int $collectionId, int $productId): bool;
}
