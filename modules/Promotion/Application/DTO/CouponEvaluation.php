<?php

declare(strict_types=1);

namespace Modules\Promotion\Application\DTO;

/**
 * Coupon evaluation result (PRD §6.10 — the server-side validation
 * verdict a checkout flow consumes): the coupon identity, the computed
 * discount share in integer minor units and the immutable rule snapshot
 * the ORDER will carry (PRD: "disimpan dalam snapshot order").
 *
 * @covers MKT-001 MKT-002 MKT-004
 */
final class CouponEvaluation
{
    /**
     * @param int                  $couponId        coupons.id
     * @param string               $code            normalized coupon code
     * @param int                  $discountMinor   computed discount share (minor units)
     * @param array<string, mixed> $snapshot        coupon rule snapshot (Coupon::snapshot())
     * @param string               $discountType    'percentage'|'fixed' (display/receipt)
     * @param int                  $discountValue   raw rule value (points or minor units)
     */
    public function __construct(
        public readonly int $couponId,
        public readonly string $code,
        public readonly int $discountMinor,
        public readonly array $snapshot,
        public readonly string $discountType,
        public readonly int $discountValue,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'coupon_id'      => $this->couponId,
            'code'           => $this->code,
            'discount_minor' => $this->discountMinor,
            'discount_type'  => $this->discountType,
            'discount_value' => $this->discountValue,
            'snapshot'       => $this->snapshot,
        ];
    }
}
