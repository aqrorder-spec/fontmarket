<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\DTO;

/**
 * Readonly full detail of a product aggregate: identity + family + styles
 * + metadata + taxonomy + license options (CAT-002/003/004/005/006). Used
 * by the public detail page, the creator edit form, and version snapshots.
 *
 * @covers CAT-002 CAT-003 CAT-004 CAT-005 CAT-006
 */
final class ProductDetail
{
    /**
     * @param list<array<string, mixed>>      $styles style rows (name, descriptors, sort_order)
     * @param array<string, mixed>|null        $metadata decoded metadata payload (incl. metadata_source)
     * @param list<array<string, mixed>>       $categories mapped category rows (id, slug, name)
     * @param list<array<string, mixed>>       $tags mapped tag rows (id, slug, name)
     * @param list<array<string, mixed>>       $licenseOptions option rows (+ template_name via the License seam)
     * @param list<array<string, mixed>>       $relatedProducts CAT-009: derived transparent related-font cards (published-only; default keeps non-public construction sites unchanged)
     */
    public function __construct(
        public readonly array $product,
        public readonly string $familyName,
        public readonly ?string $foundry,
        public readonly array $styles,
        public readonly ?array $metadata,
        public readonly array $categories,
        public readonly array $tags,
        public readonly array $licenseOptions,
        public readonly array $relatedProducts = [],
    ) {
    }

    /**
     * @return array<string, mixed> ViewModel-safe flat payload
     */
    public function toArray(): array
    {
        return [
            'product'          => $this->product,
            'family_name'      => $this->familyName,
            'foundry'          => $this->foundry,
            'styles'           => $this->styles,
            'metadata'         => $this->metadata,
            'categories'       => $this->categories,
            'tags'             => $this->tags,
            'license_options'  => $this->licenseOptions,
            'related_products' => $this->relatedProducts,
        ];
    }

    /**
     * Rehydrate from the toArray() payload (Phase-6 cache-aside hit lane:
     * the cached entry is the ViewModel-safe array form, never the DTO
     * object itself — serialize-portable across cache handlers).
     *
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        return new self(
            product: (array) ($payload['product'] ?? []),
            familyName: (string) ($payload['family_name'] ?? ''),
            foundry: isset($payload['foundry']) && $payload['foundry'] !== null ? (string) $payload['foundry'] : null,
            styles: (array) ($payload['styles'] ?? []),
            metadata: isset($payload['metadata']) ? $payload['metadata'] : null,
            categories: (array) ($payload['categories'] ?? []),
            tags: (array) ($payload['tags'] ?? []),
            licenseOptions: (array) ($payload['license_options'] ?? []),
            relatedProducts: (array) ($payload['related_products'] ?? []),
        );
    }
}
