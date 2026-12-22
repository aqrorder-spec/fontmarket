<?php

declare(strict_types=1);

namespace Tests\Support\Engagement;

use Modules\Catalog\Application\Contracts\PublishedProductQueryInterface;
use Modules\Catalog\Application\DTO\ProductCard;
use Modules\Catalog\Application\DTO\ProductDetail;
use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;

/**
 * Test double for the frozen Catalog seam consumed by Engagement
 * (PublishedProductQueryInterface — PRD §8.3 read contract): an
 * id → ProductCard map so Engagement command unit tests never depend
 * on the Catalog module's own repositories (mirrors
 * Tests\Support\Cart\StubPublishedProductQuery).
 *
 * findPublishedBySlug()/listPublished() are not consumed by the
 * Engagement unit lane and return the empty defaults.
 */
final class StubCatalogCardsQuery implements PublishedProductQueryInterface
{
    /** @param array<int, ProductCard> $cards keyed by product id */
    public function __construct(private readonly array $cards = [])
    {
    }

    public function findPublishedCardById(int $productId): ?ProductCard
    {
        return $this->cards[$productId] ?? null;
    }

    /**
     * @param list<int> $productIds
     *
     * @return array<int, ProductCard>
     */
    public function findPublishedCardsByIds(array $productIds): array
    {
        $resolved = [];

        foreach ($productIds as $productId) {
            if (isset($this->cards[$productId])) {
                $resolved[$productId] = $this->cards[$productId];
            }
        }

        return $resolved;
    }

    public function findPublishedBySlug(string $slug): ?ProductDetail
    {
        return null;
    }

    /**
     * @return PageResult<ProductCard>
     */
    public function listPublished(array $filters, PageRequest $page): PageResult
    {
        return new PageResult([], $page->page, $page->perPage, 0);
    }

    /**
     * Convenience fixture builder: a minimal published product card.
     */
    public static function card(int $productId, string $slug = 'fixture-font'): ProductCard
    {
        return ProductCard::fromRow([
            'id'                => $productId,
            'slug'              => $slug,
            'display_name'      => sprintf('%s Display', $slug),
            'family_name'       => sprintf('%s Family', $slug),
            'foundry'           => null,
            'creator_id'        => 3,
            'price_amount_minor' => 4900,
            'currency'          => 'USD',
            'published_at'      => '2026-12-23 10:00:00',
        ]);
    }
}
