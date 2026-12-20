<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Contracts;

/**
 * Derived related-products read seam (CAT-009 / PRD §16.3).
 *
 * Related fonts are TRANSPARENT — resolved from shared categories and tags
 * through the existing map tables (product_category_map / product_tag_map),
 * never manually curated. The single contract of this seam:
 *
 *   listPublishedRelated(productId, limit) -> ProductCard projection rows
 *
 * The CAT-009 acceptance ("rekomendasi tidak boleh mengungkap produk yang
 * tidak published") is the seam's core invariant: only published siblings
 * are ever returned. Ranking: shared signals (shared category + shared tag
 * occurrences) descending, product id ascending as the deterministic
 * tiebreak; the anchor product itself is never included.
 *
 * ONE statement per call regardless of sibling count (ERN-1/ERN-4 batch
 * read discipline).
 *
 * @covers CAT-009
 */
interface RelatedProductReadInterface
{
    /**
     * @param int $productId anchor product id
     * @param int $limit     bounded result size (validated by the caller)
     *
     * @return list<array<string, mixed>> ProductCard projection rows
     */
    public function listPublishedRelated(int $productId, int $limit): array;
}
