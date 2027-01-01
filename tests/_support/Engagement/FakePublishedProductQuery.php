<?php

declare(strict_types=1);

namespace Tests\Support\Engagement;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Catalog\Application\Contracts\PublishedProductQueryInterface;
use Modules\Catalog\Application\DTO\ProductCard;
use Modules\Catalog\Application\DTO\ProductDetail;

/**
 * PM-RIDER-03 (PM4-COV-01 f): the wishlist race lane's product floor —
 * every listed id answers a minimal card (the FakeReviewEligibilityQuery
 * pattern: the race under test is the UNIQUE anchor, never the
 * published-product seam, which has its own lanes).
 */
final class FakePublishedProductQuery implements PublishedProductQueryInterface
{
    /** @param list<int> $publishedProductIds */
    public function __construct(private readonly array $publishedProductIds = [])
    {
    }

    public function findPublishedCardById(int $productId): ?ProductCard
    {
        if (! in_array($productId, $this->publishedProductIds, true)) {
            return null;
        }

        return ProductCard::fromRow(['id' => $productId, 'slug' => 'lane-' . $productId]);
    }

    /**
     * @param list<int> $productIds
     *
     * @return array<int, ProductCard>
     */
    public function findPublishedCardsByIds(array $productIds): array
    {
        $cards = [];

        foreach ($productIds as $productId) {
            $card = $this->findPublishedCardById((int) $productId);

            if ($card !== null) {
                $cards[$productId] = $card;
            }
        }

        return $cards;
    }

    public function listPublished(array $filters, PageRequest $page): PageResult
    {
        return new PageResult([], $page->page, $page->perPage, 0);
    }

    public function findPublishedBySlug(string $slug): ?ProductDetail
    {
        return null;
    }
}
