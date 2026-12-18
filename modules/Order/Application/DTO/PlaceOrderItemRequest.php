<?php

declare(strict_types=1);

namespace Modules\Order\Application\DTO;

/**
 * One immutable order-item line submitted at placement time (PAY-001 /
 * CHK-003 / PRD §10.7 minimum snapshot). Every value is captured at
 * transaction time and never re-derived from live tables afterwards.
 *
 * @covers PAY-001 CHK-003
 */
final class PlaceOrderItemRequest
{
    /**
     * @param int                          $productId          catalog product id
     * @param string                       $productSlug        public slug snapshot (receipt links)
     * @param string                       $productDisplayName product name at purchase time
     * @param int                          $creatorId          creator user id
     * @param string                       $creatorDisplayName creator/store display name snapshot
     * @param int                          $licenseOptionId    per-product license option id
     * @param array<string, mixed>         $licenseSnapshot    immutable license terms snapshot
     *                                                    (template name/description/usage
     *                                                    limits/version/price basis)
     * @param int|null                     $assetVersionId    ready asset version backing
     *                                                    fulfillment (null when the product
     *                                                    has no upload linked yet)
     * @param int                          $unitPriceMinor    unit price, minor units
     * @param int                          $discountMinor      discount share, minor units
     * @param int                          $feeMinor          platform fee share, minor units
     * @param int                          $totalMinor         line total, minor units
     * @param int                          $quantity           quantity (default 1 — digital
     *                                                    seat licensing MAY raise it later)
     */
    public function __construct(
        public readonly int $productId,
        public readonly string $productSlug,
        public readonly string $productDisplayName,
        public readonly int $creatorId,
        public readonly string $creatorDisplayName,
        public readonly int $licenseOptionId,
        public readonly array $licenseSnapshot,
        public readonly ?int $assetVersionId,
        public readonly int $unitPriceMinor,
        public readonly int $discountMinor,
        public readonly int $feeMinor,
        public readonly int $totalMinor,
        public readonly int $quantity = 1,
    ) {
    }

    /**
     * Serializable row handed to the Order module's persistence layer.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'product_id'           => $this->productId,
            'product_slug'         => $this->productSlug,
            'product_display_name' => $this->productDisplayName,
            'creator_id'           => $this->creatorId,
            'creator_display_name' => $this->creatorDisplayName,
            'license_option_id'    => $this->licenseOptionId,
            'license_snapshot'     => $this->licenseSnapshot,
            'asset_version_id'     => $this->assetVersionId,
            'unit_price_minor'     => $this->unitPriceMinor,
            'discount_minor'       => $this->discountMinor,
            'fee_minor'            => $this->feeMinor,
            'total_minor'          => $this->totalMinor,
            'quantity'             => $this->quantity,
        ];
    }
}
