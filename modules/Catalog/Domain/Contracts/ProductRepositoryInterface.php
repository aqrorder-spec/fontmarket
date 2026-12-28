<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Catalog\Domain\Entities\Product;

/**
 * Product persistence contract (CAT-001..009).
 *
 * Aggregate-write methods return/pass entities; read-projection methods
 * return explicit joined row arrays (products + font_families identity:
 * family_name, foundry) because list/detail surfaces need family identity
 * next to product fields (PRD §27.2 rule 3 — explicit projections, no
 * SELECT * on known read paths).
 *
 * Implementations: Modules\Catalog\Infrastructure\Repositories\ProductRepository.
 */
interface ProductRepositoryInterface
{
    /** Insert a new product row; returns the new id. */
    public function insert(Product $product): int;

    /** Persist an aggregate update (editable fields, status, version, governance stamps). */
    /**
     * PM3-CAT-01: the conditional write — `WHERE id AND version = <the READ
     * version>` + the affected-rows verdict. False means the row raced past
     * the caller's read (nothing moved).
     */
    public function update(Product $product, int $expectedVersion): bool;

    /** Find one product by primary key (any status — use-case level gates apply). */
    public function findById(int $id): ?Product;

    /** Find one product by slug (any status — used by edit/uniqueness paths). */
    public function findBySlug(string $slug): ?Product;

    /** True when another product already uses the slug (CAT-001 unique slug). */
    public function slugExists(string $slug, ?int $ignoreId = null): bool;

    /**
     * Public listing projection (CAT-007: status = published only — REA-MAP
     * invariant 1 status-side gate). Filters: categorySlug, tagSlug, q (LIKE
     * fallback until the Search module lands; FULLTEXT index exists for the
     * search adapter).
     *
     * @param array{categorySlug?: string, tagSlug?: string, q?: string} $filters
     *
     * @return PageResult<array<string, mixed>> joined rows (product fields + family_name + foundry)
     */
    public function listPublished(array $filters, PageRequest $page): PageResult;

    /**
     * Public detail projection for one slug (published only; null otherwise).
     *
     * @return array<string, mixed>|null
     */
    public function findPublishedBySlug(string $slug): ?array;

    /**
     * Public card projection for one product id (published only; null
     * otherwise) — the ADR-0026 Engagement wishlist item floor and any
     * id-addressed public card read. Same joined row shape as
     * listPublished (product fields + family_name + foundry).
     *
     * @return array<string, mixed>|null
     */
    public function findPublishedById(int $productId): ?array;

    /**
     * Batched public card projection for many product ids (published
     * only) — the ERN-4 discipline (one WHERE IN read, never per-item
     * fan-out). Missing/unpublished ids are absent from the result.
     *
     * @param list<int> $productIds
     *
     * @return array<int, array<string, mixed>> rows keyed by product id
     */
    public function findPublishedByIds(array $productIds): array;

    /**
     * Creator-scoped listing (CAT-001: creator sees own products in every
     * status; IDOR-safe because rows are filtered by creator id).
     *
     * @param list<string>|null $statuses
     *
     * @return PageResult<array<string, mixed>> joined rows
     */
    public function listByCreator(int $creatorUserId, PageRequest $page, ?array $statuses = null): PageResult;

    /**
     * Moderation queue projection (submitted + under_review + suspended —
     * CAT-007 decision surface scope).
     *
     * @param list<string> $statuses
     *
     * @return PageResult<array<string, mixed>> joined rows
     */
    public function listForModeration(array $statuses, PageRequest $page): PageResult;
}
