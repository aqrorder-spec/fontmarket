<?php

declare(strict_types=1);

namespace Tests\Support\Cart;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Catalog\Application\Contracts\PublishedProductQueryInterface;
use Modules\Catalog\Application\DTO\ProductCard;
use Modules\Catalog\Application\DTO\ProductDetail;

/**
 * Test double for the FROZEN Catalog module seam consumed by Cart
 * (PublishedProductQueryInterface — PRD §8.3 read contract): a slug →
 * ProductDetail map so Cart command unit tests never depend on the Catalog
 * module's own repositories (mirrors Tests\Support\Catalog\
 * StubLicenseOptionQuery for the License seam).
 *
 * listPublished() is NOT used by the cart surface and returns an empty
 * page (interface completeness only).
 */
final class StubPublishedProductQuery implements PublishedProductQueryInterface
{
    /** @param array<string, ProductDetail> $details keyed by slug */
    public function __construct(private readonly array $details = [])
    {
    }

    public function findPublishedBySlug(string $slug): ?ProductDetail
    {
        return $this->details[$slug] ?? null;
    }

    /**
     * Interface completeness for the ADR-0026 additive seam method: the
     * Cart lane never resolves cards by id (returns null = "not
     * published/unknown" — the safe default).
     */
    public function findPublishedCardById(int $productId): ?ProductCard
    {
        return null;
    }

    /**
     * Interface completeness for the ADR-0026 additive seam method (the
     * Cart lane never batch-resolves cards).
     *
     * @param list<int> $productIds
     *
     * @return array<int, ProductCard>
     */
    public function findPublishedCardsByIds(array $productIds): array
    {
        return [];
    }

    public function listPublished(array $filters, PageRequest $page): PageResult
    {
        return new PageResult([], $page->page, $page->perPage, 0);
    }

    /**
     * Convenience fixture builder: a minimal published product row.
     *
     * @param array<string, mixed> $productRow overrides over the minimal row
     */
    public static function detail(string $slug, array $productRow = []): ProductDetail
    {
        return new ProductDetail(
            product: array_merge([
                'id'                => 101,
                'slug'              => $slug,
                'display_name'      => sprintf('%s Display', $slug),
                'price_amount_minor' => 4900,
                'currency'          => 'USD',
            ], $productRow),
            familyName: sprintf('%s Family', $slug),
            foundry: null,
            styles: [],
            metadata: null,
            categories: [],
            tags: [],
            licenseOptions: [],
        );
    }
}
