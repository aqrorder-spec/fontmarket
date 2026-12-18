<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\Commands;

use Modules\Catalog\Domain\Entities\FontFamily;
use Modules\Catalog\Domain\Entities\FontMetadata;
use Modules\Catalog\Domain\Entities\FontStyle;
use Modules\Catalog\Domain\Entities\Product;
use Modules\Catalog\Domain\Entities\ProductLicenseOption;

/**
 * Pure snapshot builder for product_versions (CAT-008: snapshot perubahan
 * penting dapat ditelusuri — an important change can be traced through the
 * snapshot document at each version).
 *
 * Deterministic field order + full aggregate state: identity, descriptions,
 * price, status, version, family identity, styles (ordered), metadata
 * (with recorded source), taxonomy mappings, license options.
 *
 * Pure PHP: no repositories, no CI4 dependencies — unit-testable in the
 * unit lane.
 *
 * @covers CAT-008
 */
final class ProductSnapshotAssembler
{
    /**
     * @param list<FontStyle>                 $styles
     * @param list<array<string, mixed>>      $categoryRows
     * @param list<array<string, mixed>>      $tagRows
     * @param list<ProductLicenseOption>      $options
     *
     * @return array<string, mixed> snapshot document (json_encode'd by the caller)
     */
    public static function assemble(
        Product $product,
        ?FontFamily $family,
        array $styles,
        ?FontMetadata $metadata,
        array $categoryRows,
        array $tagRows,
        array $options,
    ): array {
        return [
            'product_id'        => $product->id,
            'creator_id'        => $product->creatorId,
            'version'           => $product->version,
            'status'            => $product->statusValue(),
            'slug'              => $product->slugValue(),
            'display_name'      => $product->displayName,
            'short_description' => $product->shortDescription,
            'full_description'  => $product->fullDescription,
            'design_story'      => $product->designStory,
            'usage_notes'       => $product->usageNotes,
            'price'             => [
                'amount_minor' => $product->priceMinor,
                'currency'     => $product->currency,
            ],
            'published_at'      => $product->publishedAt,
            'archived_at'       => $product->archivedAt,
            'family'            => [
                'family_name' => $family?->familyName,
                'foundry'     => $family?->foundry,
            ],
            'styles'            => array_map(
                static fn (FontStyle $style): array => $style->toArray(),
                $styles,
            ),
            'metadata'          => $metadata?->toArray(),
            'categories'        => $categoryRows,
            'tags'              => $tagRows,
            'license_options'   => array_map(
                static fn (ProductLicenseOption $option): array => $option->toArray(),
                $options,
            ),
        ];
    }
}
