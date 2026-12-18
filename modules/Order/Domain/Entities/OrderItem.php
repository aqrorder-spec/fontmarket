<?php

declare(strict_types=1);

namespace Modules\Order\Domain\Entities;

use InvalidArgumentException;

/**
 * One immutable order-item snapshot line (PAY-001/CHK-003; PRD §10.7
 * order_items row). Every value is captured at placement time (license
 * terms, product/creator identity, asset version pin) and NEVER
 * re-derived from live tables afterwards — CHK-003/LIC-002 immutability.
 *
 * license_snapshot is carried as the raw JSON string (storage shape);
 * read-side queries decode it for presentation/consumers.
 *
 * @covers PAY-001 CHK-003 LIC-002
 */
final class OrderItem
{
    /**
     * @param int      $productId          catalog product id (snapshot anchor)
     * @param string   $productSlug        slug snapshot (receipt links)
     * @param string   $productDisplayName product name at purchase time
     * @param int      $creatorId          creator user id snapshot
     * @param string   $creatorDisplayName creator/store display name snapshot
     * @param int      $licenseOptionId    per-product license option id
     * @param string   $licenseSnapshot    immutable license terms JSON
     * @param int|null $assetVersionId     ready asset version backing fulfillment
     *                                     (NULL allowed: product may lack uploads at purchase)
     * @param int      $unitPriceMinor     unit price, minor units
     * @param int      $discountMinor      discount share, minor units
     * @param int      $feeMinor           platform fee share, minor units
     * @param int      $totalMinor         line total, minor units
     * @param int      $quantity           quantity (>= 1; digital seat licensing MAY raise it later)
     */
    private function __construct(
        public readonly ?int $id,
        public readonly int $orderId,
        public readonly int $productId,
        public readonly string $productSlug,
        public readonly string $productDisplayName,
        public readonly int $creatorId,
        public readonly string $creatorDisplayName,
        public readonly int $licenseOptionId,
        public readonly string $licenseSnapshot,
        public readonly ?int $assetVersionId,
        public readonly int $unitPriceMinor,
        public readonly int $discountMinor,
        public readonly int $feeMinor,
        public readonly int $totalMinor,
        public readonly int $quantity,
    ) {
        if ($this->quantity < 1) {
            throw new InvalidArgumentException('Order item quantity must be at least 1.');
        }

        if ($this->unitPriceMinor < 0 || $this->discountMinor < 0 || $this->feeMinor < 0 || $this->totalMinor < 0) {
            throw new InvalidArgumentException('Order item money fields must be non-negative minor units.');
        }

        if ($this->licenseSnapshot === '') {
            throw new InvalidArgumentException('Order item requires a license snapshot document.');
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            orderId: (int) ($row['order_id'] ?? 0),
            productId: (int) ($row['product_id'] ?? 0),
            productSlug: (string) ($row['product_slug'] ?? ''),
            productDisplayName: (string) ($row['product_display_name'] ?? ''),
            creatorId: (int) ($row['creator_id'] ?? 0),
            creatorDisplayName: (string) ($row['creator_display_name'] ?? ''),
            licenseOptionId: (int) ($row['license_option_id'] ?? 0),
            licenseSnapshot: (string) ($row['license_snapshot'] ?? ''),
            assetVersionId: isset($row['asset_version_id']) && $row['asset_version_id'] !== null
                ? (int) $row['asset_version_id']
                : null,
            unitPriceMinor: (int) ($row['unit_price_minor'] ?? 0),
            discountMinor: (int) ($row['discount_minor'] ?? 0),
            feeMinor: (int) ($row['fee_minor'] ?? 0),
            totalMinor: (int) ($row['total_minor'] ?? 0),
            quantity: (int) ($row['quantity'] ?? 1),
        );
    }

    /**
     * Build a placement-time line from the application DTO payload
     * (PlaceOrderItemRequest::toArray shape, order_id not yet assigned).
     *
     * @param array<string, mixed> $item
     */
    public static function fromPlacementRow(int $orderId, array $item): self
    {
        return new self(
            null,
            $orderId,
            (int) ($item['product_id'] ?? 0),
            (string) ($item['product_slug'] ?? ''),
            (string) ($item['product_display_name'] ?? ''),
            (int) ($item['creator_id'] ?? 0),
            (string) ($item['creator_display_name'] ?? ''),
            (int) ($item['license_option_id'] ?? 0),
            self::encodeSnapshot($item['license_snapshot'] ?? []),
            isset($item['asset_version_id']) && $item['asset_version_id'] !== null
                ? (int) $item['asset_version_id']
                : null,
            (int) ($item['unit_price_minor'] ?? 0),
            (int) ($item['discount_minor'] ?? 0),
            (int) ($item['fee_minor'] ?? 0),
            (int) ($item['total_minor'] ?? 0),
            (int) ($item['quantity'] ?? 1),
        );
    }

    /**
     * @param array<string, mixed>|string $snapshot
     */
    private static function encodeSnapshot(array|string $snapshot): string
    {
        if (is_string($snapshot)) {
            return $snapshot;
        }

        $encoded = json_encode($snapshot);

        return $encoded === false ? '{}' : $encoded;
    }

    /**
     * Insert payload (explicit columns; created_at is written by the
     * repository from the Clock inside the placement transaction).
     *
     * @return array<string, string|int|null>
     */
    public function toInsertRow(): array
    {
        return [
            'order_id'              => $this->orderId,
            'product_id'            => $this->productId,
            'product_slug'          => $this->productSlug,
            'product_display_name'  => $this->productDisplayName,
            'creator_id'            => $this->creatorId,
            'creator_display_name'  => $this->creatorDisplayName,
            'license_option_id'     => $this->licenseOptionId,
            'license_snapshot'      => $this->licenseSnapshot,
            'asset_version_id'      => $this->assetVersionId,
            'unit_price_minor'      => $this->unitPriceMinor,
            'discount_minor'        => $this->discountMinor,
            'fee_minor'             => $this->feeMinor,
            'total_minor'           => $this->totalMinor,
            'quantity'             => $this->quantity,
        ];
    }

    /**
     * @return array<string, mixed> ViewModel-safe payload (license_snapshot
     * stays as the raw JSON string; read-side queries decode it)
     */
    public function toArray(): array
    {
        return [
            'id'                    => $this->id,
            'order_id'              => $this->orderId,
            'product_id'            => $this->productId,
            'product_slug'          => $this->productSlug,
            'product_display_name'  => $this->productDisplayName,
            'creator_id'            => $this->creatorId,
            'creator_display_name'  => $this->creatorDisplayName,
            'license_option_id'     => $this->licenseOptionId,
            'license_snapshot'      => $this->licenseSnapshot,
            'asset_version_id'      => $this->assetVersionId,
            'unit_price_minor'      => $this->unitPriceMinor,
            'discount_minor'        => $this->discountMinor,
            'fee_minor'             => $this->feeMinor,
            'total_minor'           => $this->totalMinor,
            'quantity'             => $this->quantity,
        ];
    }
}
