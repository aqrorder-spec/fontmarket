<?php

declare(strict_types=1);

namespace Modules\Promotion\Application\Contracts;

use Modules\Promotion\Application\DTO\CouponEvaluation;
use Modules\Promotion\Domain\Exceptions\InvalidCoupon;

/**
 * Frozen cross-module seam: server-side coupon evaluation for a checkout
 * cart (PRD §6.10 "Setiap promo harus tervalidasi server-side").
 *
 * Consumed by the Checkout module at BOTH coupon-apply time (session
 * state change) and confirm time (live re-evaluation, CHK-002 discipline
 * — the initiation-time verdict is never trusted). PURE READ: no
 * redemption row is written here; recording happens through the
 * CouponRedemptionRecorderInterface inside the confirm transaction.
 *
 * Implementation: Modules\Promotion\Application\Commands\EvaluateCoupon.
 *
 * @covers MKT-001 MKT-002 MKT-003
 */
interface CartPromotionInterface
{
    /**
     * Validate a typed coupon code against a live cart summary.
     *
     * @param string    $code              buyer-typed coupon code (case-insensitive)
     * @param int       $buyerId           the checkout actor (per-user limit counting)
     * @param int       $subtotalMinor     CURRENT cart/order subtotal in minor units
     * @param list<int> $licenseTemplateIds license template ids present on the cart lines
     *
     * @throws InvalidCoupon refusal with machine reason (not_found, not_started,
     *                       expired, global_exhausted, user_exhausted,
     *                       below_min_cart, no_eligible_lines)
     */
    public function evaluate(
        string $code,
        int $buyerId,
        int $subtotalMinor,
        array $licenseTemplateIds,
    ): CouponEvaluation;
}
