<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Catalog\Application\DTO\ProductCard;
use Modules\Catalog\Application\DTO\ProductDetail;

/**
 * Cross-module read contract over the PUBLIC catalog (CAT-007; REA-MAP §3
 * "PublishedProductQuery"). Consumers: the storefront controllers here,
 * the future Search module (SRC-001 published-only results), and any
 * module needing published product reads (PRD §8.3: reads across modules go
 * through explicit Query Contracts).
 *
 * FROZEN SEAM: adding methods later is backward-compatible; changing these
 * signatures is not. Visibility is resolved here (status = published, the
 * only publicly eligible status — REA-MAP invariant 1); callers cannot
 * opt out.
 */
interface PublishedProductQueryInterface
{
    /**
     * Public listing of published products with bounded, allowlisted
     * pagination (PRD §27.2 rules 6-7). Filters: categorySlug, tagSlug, q.
     *
     * @param array{categorySlug?: string, tagSlug?: string, q?: string} $filters
     *
     * @return PageResult<ProductCard>
     */
    public function listPublished(array $filters, PageRequest $page): PageResult;

    /**
     * Public detail for one slug; null for unknown or not-published products
     * (callers render 404 behavior, never exceptions, on the read path).
     */
    public function findPublishedBySlug(string $slug): ?ProductDetail;
}
