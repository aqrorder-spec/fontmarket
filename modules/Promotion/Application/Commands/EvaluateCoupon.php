<?php

declare(strict_types=1);

namespace Modules\Promotion\Application\Commands;

use Common\Time\Clock;
use Modules\Promotion\Application\Contracts\CartPromotionInterface;
use Modules\Promotion\Application\DTO\CouponEvaluation;
use Modules\Promotion\Domain\Contracts\CouponRepositoryInterface;
use Modules\Promotion\Domain\Entities\Coupon;
use Modules\Promotion\Domain\Exceptions\InvalidCoupon;

/**
 * Server-side coupon evaluation use case (PRD §6.10; implements the
 * frozen CartPromotionInterface seam consumed by Checkout).
 *
 * Rule order is FIXED so combinations stay unambiguous (PRD: "memiliki
 * kombinasi aturan yang tidak ambigu"):
 *   1. identity + active switch   -> not_found (indistinguishable)
 *   2. validity window            -> not_started / expired
 *   3. global usage limit         -> global_exhausted
 *   4. per-user usage limit       -> user_exhausted
 *   5. minimum cart amount        -> below_min_cart
 *   6. eligible license templates -> no_eligible_lines
 * Then the discount share is computed on the CURRENT subtotal (integer
 * minor math, floor division — never float).
 *
 * PURE READ: usage counts come from coupon_redemptions rows (each row =
 * one placed order carrying the coupon — ADR-0019 conservative rule).
 *
 * @covers MKT-001 MKT-002 MKT-003
 */
final class EvaluateCoupon implements CartPromotionInterface
{
    public function __construct(
        private readonly CouponRepositoryInterface $coupons,
        private readonly Clock $clock,
    ) {
    }

    public function evaluate(
        string $code,
        int $buyerId,
        int $subtotalMinor,
        array $licenseTemplateIds,
    ): CouponEvaluation {
        $coupon = $this->coupons->findActiveByCode(strtoupper(trim($code)));

        if ($coupon === null) {
            throw InvalidCoupon::notFound();
        }

        // (2) Window (inclusive bounds; open ends unbounded).
        if (! $coupon->withinWindow($this->clock->nowString())) {
            throw $coupon->startsAt !== null && $this->clock->nowString() < $coupon->startsAt
                ? InvalidCoupon::notStarted()
                : InvalidCoupon::expired();
        }

        // (3) Global usage limit.
        if ($coupon->usageLimitGlobal !== null
            && $this->coupons->countGlobalRedemptions((int) $coupon->id) >= $coupon->usageLimitGlobal
        ) {
            throw InvalidCoupon::globalExhausted();
        }

        // (4) Per-user usage limit.
        if ($coupon->usageLimitPerUser !== null
            && $this->coupons->countUserRedemptions((int) $coupon->id, $buyerId) >= $coupon->usageLimitPerUser
        ) {
            throw InvalidCoupon::userExhausted();
        }

        // (5) Minimum cart amount.
        if ($coupon->minCartAmountMinor !== null && $subtotalMinor < $coupon->minCartAmountMinor) {
            throw InvalidCoupon::belowMinCart();
        }

        // (6) Eligible license templates.
        if (! $coupon->eligibleForCart($licenseTemplateIds)) {
            throw InvalidCoupon::noEligibleLines();
        }

        return new CouponEvaluation(
            couponId: (int) $coupon->id,
            code: $coupon->code,
            discountMinor: $coupon->discountFor($subtotalMinor),
            snapshot: $coupon->snapshot(),
            discountType: $coupon->discountType->value,
            discountValue: $coupon->discountValue,
        );
    }
}
