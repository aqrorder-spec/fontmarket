<?php

declare(strict_types=1);

namespace Modules\License\Application\DTO;

/**
 * Purchase-library row (LIC-004): one entitlement with the purchase-time
 * display facts joined from order_items / orders / license_snapshots
 * (cross-module READ via SQL JOIN — the accepted read pattern per REA-MAP
 * §8 spirit, identical to Catalog/Search projecting font_families).
 *
 * Product display identity comes from order_items (the purchase snapshot),
 * NOT from a live products join — later product renames never rewrite the
 * buyer's purchase record (invariant 11).
 *
 * @covers LIC-004
 */
final class EntitlementSummary
{
    /**
     * @param array<string, mixed> $terms decoded license_snapshots.terms_snapshot
     */
    public function __construct(
        public readonly int $id,
        public readonly int $orderId,
        public readonly int $productId,
        public readonly string $productDisplayName,
        public readonly string $productSlug,
        public readonly string $status,
        public readonly string $orderNumber,
        public readonly ?int $assetVersionId,
        public readonly ?string $grantedAt,
        public readonly ?string $paidAt,
        public readonly array $terms,
    ) {
    }

    /**
     * @param array<string, mixed> $row joined projection row
     */
    public static function fromRow(array $row): self
    {
        $terms = [];

        if (isset($row['terms_snapshot']) && is_string($row['terms_snapshot']) && $row['terms_snapshot'] !== '') {
            $decoded = json_decode($row['terms_snapshot'], true);
            $terms = is_array($decoded) ? $decoded : [];
        }

        return new self(
            id: (int) ($row['id'] ?? 0),
            orderId: (int) ($row['order_id'] ?? 0),
            productId: (int) ($row['product_id'] ?? 0),
            productDisplayName: (string) ($row['product_display_name'] ?? ''),
            productSlug: (string) ($row['product_slug'] ?? ''),
            status: (string) ($row['status'] ?? ''),
            orderNumber: (string) ($row['order_number'] ?? ''),
            assetVersionId: isset($row['asset_version_id']) ? (int) $row['asset_version_id'] : null,
            grantedAt: isset($row['granted_at']) ? (string) $row['granted_at'] : null,
            paidAt: isset($row['paid_at']) ? (string) $row['paid_at'] : null,
            terms: $terms,
        );
    }

    /** @return array<string, mixed> ViewModel contract for views */
    public function toArray(): array
    {
        return [
            'id'                  => $this->id,
            'order_id'            => $this->orderId,
            'product_id'          => $this->productId,
            'product_display_name' => $this->productDisplayName,
            'product_slug'        => $this->productSlug,
            'status'              => $this->status,
            'order_number'        => $this->orderNumber,
            'asset_version_id'    => $this->assetVersionId,
            'granted_at'          => $this->grantedAt,
            'paid_at'             => $this->paidAt,
            'terms'               => $this->terms,
        ];
    }
}
