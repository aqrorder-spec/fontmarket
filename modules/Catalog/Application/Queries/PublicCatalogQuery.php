<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\Queries;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Common\Cache\CacheAside;
use Common\Cache\CacheNamespaces;
use Modules\Catalog\Application\Contracts\PublishedProductQueryInterface;
use Modules\Catalog\Application\DTO\ProductCard;
use Modules\Catalog\Application\DTO\ProductDetail;
use Modules\Catalog\Domain\Contracts\FontMetadataRepositoryInterface;
use Modules\Catalog\Domain\Contracts\FontStyleRepositoryInterface;
use Modules\Catalog\Domain\Contracts\ProductLicenseOptionRepositoryInterface;
use Modules\Catalog\Domain\Contracts\ProductRepositoryInterface;
use Modules\Catalog\Domain\Entities\Product;
use Modules\Catalog\Domain\Contracts\RelatedProductReadInterface;
use Modules\Catalog\Domain\Contracts\TaxonomyRepositoryInterface;
use Modules\Catalog\Domain\Entities\FontStyle;
use Modules\Catalog\Domain\Entities\ProductLicenseOption;
use Modules\License\Application\Contracts\LicenseOptionQueryInterface;

/**
 * Read side over the PUBLIC catalog (CAT-007: published-only; REA-MAP
 * invariant 1 status-side gate). Implements the frozen cross-module
 * PublishedProductQueryInterface seam (future Search module consumes it —
 * SRC-001 "hasil hanya memuat produk published dan eligible").
 *
 * Read-only: no authorization gate here — public catalog read is the
 * default grant for guests and users (Permissions::CATALOG_PUBLIC_READ);
 * the storefront controllers render without further checks, while
 * moderation/creator surfaces use their own gated queries.
 *
 * License template names on the detail projection are resolved through the
 * frozen License module seam (LicenseOptionQueryInterface) — Catalog never
 * reads license_templates directly (PRD §8.3). The whole detail projection
 * has a FIXED read budget (ERN-4): product + styles + metadata + options +
 * ONE batched license-template read (findMany) + categories + tags — the
 * count never grows with the number of options or styles.
 *
 * CAT-009 adds the related-fonts read as the 8th seam of the same fixed
 * budget: ONE derived statement (shared category/tag siblings,
 * published-only) regardless of sibling count — the budget stays
 * constant no matter how many relatives the product has.
 *
 * @covers CAT-003 CAT-005 CAT-006 CAT-007 CAT-009
 */
final class PublicCatalogQuery implements PublishedProductQueryInterface
{
    /** CAT-009: bounded related-font card count on the detail page (MAY scope; documented constant). */
    private const RELATED_LIMIT = 8;

    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly FontStyleRepositoryInterface $styles,
        private readonly FontMetadataRepositoryInterface $metadata,
        private readonly TaxonomyRepositoryInterface $taxonomy,
        private readonly ProductLicenseOptionRepositoryInterface $options,
        private readonly LicenseOptionQueryInterface $licenseTemplates,
        private readonly RelatedProductReadInterface $relatedRead,
    ) {
    }

    public function listPublished(array $filters, PageRequest $page): PageResult
    {
        // Phase-6 cache-aside (PRD §15.2 "homepage curated products" /
        // public listing): the composed projection is cached under the
        // catalog.products namespace; every product write use case bumps
        // the namespace version after commit (see the command invalidation
        // calls), so the TTL is a missed-write ceiling only.
        $suffix = 'list.' . hash('xxh64', serialize([
            $filters,
            $page->page,
            $page->perPage,
            $page->sort,
        ])) . '.' . $page->page;

        $cached = CacheAside::remember(
            CacheNamespaces::CATALOG_PRODUCTS,
            $suffix,
            function () use ($filters, $page): array {
                $result = $this->products->listPublished($filters, $page);

                return [
                    'rows'    => $result->items,
                    'page'    => $result->page,
                    'perPage' => $result->perPage,
                    'total'   => $result->total,
                ];
            },
        );

        $cards = array_map(
            static fn (array $row): ProductCard => ProductCard::fromRow($row),
            $cached['rows'],
        );

        return new PageResult($cards, $cached['page'], $cached['perPage'], $cached['total']);
    }

    public function findPublishedBySlug(string $slug): ?ProductDetail
    {
        // Phase-6 cache-aside (PRD §15.2 "public product detail
        // projection"): the composed DTO's ViewModel-safe array form is
        // cached under catalog.products; a null (unknown slug) is never
        // cached (bounded re-read, per the CacheAside contract).
        $cached = CacheAside::remember(
            CacheNamespaces::CATALOG_PRODUCTS,
            'slug.' . $slug,
            fn (): ?array => $this->composeDetail($slug)?->toArray(),
        );

        return $cached === null ? null : ProductDetail::fromArray($cached);
    }

    public function findPublishedCardById(int $productId): ?ProductCard
    {
        // ADR-0026 Engagement seam: ONE joined row, no composed-detail
        // budget, no cache token (wishlist reads are authenticated and
        // low-traffic; correctness of the published-status gate outranks
        // any caching benefit here).
        $row = $this->products->findPublishedById($productId);

        return $row === null ? null : ProductCard::fromRow($row);
    }

    public function findPublishedCardsByIds(array $productIds): array
    {
        // ADR-0026 Engagement seam: ONE WHERE IN read (ERN-4 batched
        // discipline — the card budget stays constant regardless of the
        // wishlist page size).
        $cards = [];

        foreach ($this->products->findPublishedByIds($productIds) as $productId => $row) {
            $cards[(int) $productId] = ProductCard::fromRow($row);
        }

        return $cards;
    }

    /**
     * Composes the full detail projection (the uncached budget: product
     * + styles + metadata + options + one batched template read + taxonomy
     * + the bounded related-font read).
     */
    private function composeDetail(string $slug): ?ProductDetail
    {
        $row = $this->products->findPublishedBySlug($slug);

        if ($row === null) {
            return null;
        }

        $productId  = (int) ($row['id'] ?? 0);
        $familyId  = (int) ($row['font_family_id'] ?? 0);

        $styles = array_map(
            static fn (FontStyle $style): array => $style->toArray(),
            $this->styles->listByFamily($familyId),
        );

        $metadataEntity = $this->metadata->findByFamily($familyId);

        $options = $this->options->listByProduct($productId, true);

        // ERN-4 (external audit P1-1): license template names resolve in ONE
        // batched seam read (findMany), never per-option find() fan-out —
        // the detail-page query budget stays constant regardless of how
        // many options or styles the product carries.
        $templateIds = array_values(array_unique(array_map(
            static fn (ProductLicenseOption $option): int => $option->licenseTemplateId,
            $options,
        )));

        $templates = $templateIds === [] ? [] : $this->licenseTemplates->findMany($templateIds);

        $licenseOptions = array_map(
            static function (ProductLicenseOption $option) use ($templates): array {
                $template = $templates[$option->licenseTemplateId] ?? null;

                return $option->toArray() + ['template_name' => $template?->name];
            },
            $options,
        );

        $relatedProducts = array_map(
            static fn (array $row): array => ProductCard::fromRow($row)->toArray(),
            $this->relatedRead->listPublishedRelated($productId, self::RELATED_LIMIT),
        );

        return new ProductDetail(
            // PM-RIDER-03 (PM3-CAT-07): the public row is normalized through
            // the entity's own typed shape (Product::fromRow()->toArray())
            // — the creator surface's shape exactly, is_int holds on both
            // (the raw driver row carried string ids under SQLite). The
            // joined extras the detail view reads (family_name/foundry)
            // ride alongside, unchanged.
            product: Product::fromRow($row)->toArray() + [
                'family_name' => (string) ($row['family_name'] ?? ''),
                'foundry'     => isset($row['foundry']) && $row['foundry'] !== null ? (string) $row['foundry'] : null,
            ],
            familyName: (string) ($row['family_name'] ?? ''),
            foundry: isset($row['foundry']) && $row['foundry'] !== null ? (string) $row['foundry'] : null,
            styles: $styles,
            metadata: $metadataEntity?->toArray(),
            categories: $this->taxonomy->categoriesForProduct($productId),
            tags: $this->taxonomy->tagsForProduct($productId),
            licenseOptions: $licenseOptions,
            relatedProducts: $relatedProducts,
        );
    }
}
