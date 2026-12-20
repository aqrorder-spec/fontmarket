<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\Queries;

use Modules\Catalog\Application\DTO\ProductCard;
use Modules\Catalog\Domain\Contracts\CollectionRepositoryInterface;

/**
 * Public read side over platform-curated collections (CAT-009):
 *
 *   listVisible()      index cards — every VISIBLE collection with its
 *                      PUBLISHED product count
 *   findVisibleBySlug() detail — a VISIBLE collection + its ordered
 *                      PUBLISHED product cards
 *
 * Read-only: collection reads are the public grant (guests and users
 * alike — the same posture as PublicCatalogQuery); the admin curation
 * surface uses its own gated commands. The CAT-009 acceptance
 * ("rekomendasi tidak boleh mengungkap produk yang tidak published") is
 * enforced BELOW this layer: the repository projection filters
 * status = published, so this query physically cannot carry an
 * unpublished product to a public page.
 *
 * Read budget: index = 2 statements (collection list + one grouped
 * published-count pass); detail = 2 statements (collection row + one
 * ordered published-product projection). Constant, never fan-out.
 *
 * @covers CAT-009
 */
final class CollectionsQuery
{
    public function __construct(
        private readonly CollectionRepositoryInterface $collections,
    ) {
    }

    /**
     * @return list<array<string, mixed>> ViewModel-ready collection cards
     */
    public function listVisible(): array
    {
        $counts = $this->collections->publishedProductCounts();

        $cards = [];

        foreach ($this->collections->list(false) as $collection) {
            $cards[] = [
                'id'           => $collection->id,
                'slug'         => $collection->slug,
                'title'        => $collection->title,
                'description'  => $collection->description,
                'productCount' => $counts[$collection->id ?? 0] ?? 0,
            ];
        }

        return $cards;
    }

    /**
     * @return array{collection: array<string, mixed>, products: list<array<string, mixed>>}|null
     */
    public function findVisibleBySlug(string $slug): ?array
    {
        $collection = $this->collections->findBySlug($slug);

        if ($collection === null) {
            return null;
        }

        $products = array_map(
            static fn (array $row): array => ProductCard::fromRow($row)->toArray(),
            $this->collections->listPublishedProductCards((int) $collection->id),
        );

        return [
            'collection' => [
                'id'          => $collection->id,
                'slug'        => $collection->slug,
                'title'       => $collection->title,
                'description' => $collection->description,
            ],
            'products'   => $products,
        ];
    }
}
