<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Entities;

/**
 * product_assets link row (PRD §10.2; the Asset module owns the table per
 * PLAN.md §3 migration order step 6).
 *
 * A link always pins an EXACT asset_version_id — published products keep
 * referencing the version they were attached to even after the creator
 * uploads a newer one (STR-007 immutable versioning).
 *
 * Cross-module note (PRD §8.3): the product's OWN ownership check belongs
 * to the Catalog module; the Asset-side use case only guards the ASSET's
 * ownership and the version's readiness. See AttachProductAsset docblock
 * (NEEDS_REVIEW: product-side IDOR verification lands with Catalog).
 *
 * @covers STR-007
 */
final class ProductAsset
{
    public function __construct(
        public readonly ?int $id,
        public readonly int $productId,
        public readonly int $assetId,
        public readonly int $assetVersionId,
        public readonly string $role,
        public readonly ?string $createdAt,
    ) {
        if ($role === '' || strlen($role) > 64) {
            throw new \InvalidArgumentException('Product asset role must be 1..64 characters.');
        }
    }

    /**
     * New link before first persistence.
     */
    public static function link(int $productId, int $assetId, int $assetVersionId, string $role): self
    {
        return new self(null, $productId, $assetId, $assetVersionId, $role, null);
    }

    /**
     * Repository hydration seam (::fromRow).
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            productId: (int) $row['product_id'],
            assetId: (int) $row['asset_id'],
            assetVersionId: (int) $row['asset_version_id'],
            role: (string) ($row['role'] ?? ''),
            createdAt: $row['created_at'] ?? null,
        );
    }

    /**
     * CI4 4.7 DataConverter seam (model $returnType binding).
     *
     * @param array<string, mixed> $row
     */
    public static function reconstruct(array $row): self
    {
        return self::fromRow($row);
    }

    /**
     * Persistable row shape (model allowed fields only).
     *
     * @return array<string, int|string>
     */
    public function toRow(): array
    {
        return [
            'product_id'       => $this->productId,
            'asset_id'         => $this->assetId,
            'asset_version_id' => $this->assetVersionId,
            'role'             => $this->role,
        ];
    }
}
