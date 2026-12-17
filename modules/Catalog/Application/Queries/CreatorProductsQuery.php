<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\Queries;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Catalog\Application\DTO\CreatorProductRow;
use Modules\Catalog\Application\DTO\ProductDetail;
use Modules\Catalog\Domain\Contracts\FontFamilyRepositoryInterface;
use Modules\Catalog\Domain\Contracts\FontMetadataRepositoryInterface;
use Modules\Catalog\Domain\Contracts\FontStyleRepositoryInterface;
use Modules\Catalog\Domain\Contracts\ProductLicenseOptionRepositoryInterface;
use Modules\Catalog\Domain\Contracts\ProductRepositoryInterface;
use Modules\Catalog\Domain\Contracts\TaxonomyRepositoryInterface;
use Modules\Catalog\Domain\Entities\ProductLicenseOption;
use Modules\License\Application\Contracts\LicenseOptionQueryInterface;

/**
 * Creator-scoped read side over own products (CAT-001: creator sees own
 * products in every status — drafts included; never other creators').
 *
 * IDOR-safe by construction: every read is filtered by the creator's own
 * user id; productForEdit() returns null for foreign products (404
 * semantics) instead of leaking existence.
 *
 * Read-only; the controller enforces the CATALOG_PRODUCTS_VIEW_OWN /
 * CATALOG_PRODUCTS_MANAGE surface, authoritative checks live in the
 * use cases (RBAC-REQ-03).
 *
 * @covers CAT-001 CAT-002 CAT-004 CAT-006
 */
final class CreatorProductsQuery
{
    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly FontFamilyRepositoryInterface $families,
        private readonly FontStyleRepositoryInterface $styles,
        private readonly FontMetadataRepositoryInterface $metadata,
        private readonly TaxonomyRepositoryInterface $taxonomy,
        private readonly ProductLicenseOptionRepositoryInterface $options,
        private readonly LicenseOptionQueryInterface $licenseTemplates,
    ) {
    }

    /**
     * @return PageResult<CreatorProductRow>
     */
    public function listForCreator(int $creatorUserId, PageRequest $page): PageResult
    {
        $result = $this->products->listByCreator($creatorUserId, $page);

        $rows = array_map(
            static fn (array $row): CreatorProductRow => CreatorProductRow::fromRow($row),
            $result->items,
        );

        return new PageResult($rows, $result->page, $result->perPage, $result->total);
    }

    /**
     * Full aggregate detail for the creator edit surface; null when the
     * product is unknown or belongs to another creator (IDOR-safe read).
     */
    public function productForEdit(int $productId, int $creatorUserId): ?ProductDetail
    {
        $product = $this->products->findById($productId);

        if ($product === null || $product->creatorId !== $creatorUserId) {
            return null;
        }

        $family = $this->families->findById($product->fontFamilyId);

        $styles = array_map(
            static fn (\Modules\Catalog\Domain\Entities\FontStyle $style): array => $style->toArray(),
            $this->styles->listByFamily($product->fontFamilyId),
        );

        $metadataEntity = $this->metadata->findByFamily($product->fontFamilyId);

        $options = array_map(
            fn (ProductLicenseOption $option): array => $option->toArray() + [
                'template_name' => $this->licenseTemplates->find($option->licenseTemplateId)?->name,
            ],
            $this->options->listByProduct((int) ($product->id ?? 0), false),
        );

        return new ProductDetail(
            product: $product->toArray(),
            familyName: $family?->familyName ?? '',
            foundry: $family?->foundry,
            styles: $styles,
            metadata: $metadataEntity?->toArray(),
            categories: $this->taxonomy->categoriesForProduct((int) ($product->id ?? 0)),
            tags: $this->taxonomy->tagsForProduct((int) ($product->id ?? 0)),
            licenseOptions: $options,
        );
    }
}
