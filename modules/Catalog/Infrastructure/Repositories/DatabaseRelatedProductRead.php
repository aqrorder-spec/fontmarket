<?php

declare(strict_types=1);

namespace Modules\Catalog\Infrastructure\Repositories;

use Modules\Catalog\Domain\Contracts\RelatedProductReadInterface;
use Modules\Catalog\Domain\Enums\ProductStatus;

/**
 * MySQL/SQLite implementation of the derived related-products read
 * (CAT-009 / PRD §16.3; ERN-5 lineage: the SQL lives in Infrastructure,
 * the Application read model orchestrates only).
 *
 * Transparency rule (PRD §16.3 "Related fonts berdasarkan kategori/tag
 * yang transparan"): related fonts are DERIVED from shared categories and
 * tags through the existing map tables — no curation rows anywhere.
 *
 * ONE statement per call: the shared-signal set is a UNION ALL of the
 * category-joined and tag-joined sibling map rows, aggregated per sibling
 * product, ranked by shared signals DESC then product id ASC (the
 * deterministic tiebreak), bounded by the validated limit.
 *
 * The CAT-009 acceptance — "rekomendasi tidak boleh mengungkap produk
 * yang tidak published" — is enforced in the statement itself: the
 * sibling join carries products.status = published, so drafts and every
 * other status can never surface, and the anchor product is excluded.
 *
 * @covers CAT-009
 */
final class DatabaseRelatedProductRead implements RelatedProductReadInterface
{
    public function listPublishedRelated(int $productId, int $limit): array
    {
        $limit = max(1, $limit);

        $products = db()->prefixTable('products');
        $families = db()->prefixTable('font_families');
        $catMap   = db()->prefixTable('product_category_map');
        $tagMap   = db()->prefixTable('product_tag_map');

        $sql = <<<SQL
            SELECT p.id, p.slug, p.display_name, p.price_amount_minor, p.currency,
                   p.published_at, p.creator_id,
                   ff.family_name, ff.foundry,
                   COUNT(*) AS shared_signals
            FROM (
                SELECT m2.product_id AS sibling_id
                FROM {$catMap} m1
                JOIN {$catMap} m2 ON m2.category_id = m1.category_id
                WHERE m1.product_id = ?
                UNION ALL
                SELECT t2.product_id AS sibling_id
                FROM {$tagMap} t1
                JOIN {$tagMap} t2 ON t2.tag_id = t1.tag_id
                WHERE t1.product_id = ?
            ) s
            JOIN {$products} p ON p.id = s.sibling_id
            JOIN {$families} ff ON ff.id = p.font_family_id
            WHERE p.status = ? AND p.id != ?
            GROUP BY p.id, p.slug, p.display_name, p.price_amount_minor, p.currency,
                     p.published_at, p.creator_id, ff.family_name, ff.foundry
            ORDER BY shared_signals DESC, p.id ASC
            LIMIT {$limit}
            SQL;

        return db()->query($sql, [$productId, $productId, ProductStatus::PUBLISHED->value, $productId])
            ->getResultArray();
    }
}
