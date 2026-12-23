<?php

declare(strict_types=1);

namespace Modules\Checkout\Domain\Exceptions;

use DomainException;
use Modules\Promotion\Domain\Exceptions\InvalidCoupon;

/**
 * The session's attached coupon was REFUSED at confirm-time LIVE
 * re-evaluation (PRD §6.10: server-side validation; CHK-002 discipline).
 *
 * Loud by design: the order price never changes silently — the buyer is
 * sent back to the session page to remove the coupon (or the wait out
 * the window) and confirm again.
 *
 * @covers MKT-001 CHK-002
 */
final class CouponNoLongerValid extends DomainException
{
    public static function fromRefusal(InvalidCoupon $refused): self
    {
        return new self(sprintf(
            'Coupon no longer valid (%s) — remove it and confirm again.',
            $refused->reason,
        ));
    }

    /**
     * MKT-001 (wave 3): the claim-time exhaustion — the limits held at
     * evaluation but a concurrent confirm took the last slot inside the
     * confirm boundary; the buyer gets the same loud refusal.
     */
    public static function fromClaimExhaustion(\Modules\Promotion\Domain\Exceptions\CouponExhausted $exhausted): self
    {
        return new self(sprintf(
            'Coupon no longer valid (%s) — remove it and confirm again.',
            $exhausted->reason,
        ));
    }

    /**
     * F-03 (financial P0 wave): the evaluation snapshot carried an
     * unsupported/absent coupon funding source — the order is NEVER
     * placed under an unknown discount-funding policy (ADR-0019 'platform'
     * is the only accepted posture).
     */
    public static function forFundingSource(string $couponCode, string $fundingSource): self
    {
        return new self(sprintf(
            'Coupon "%s" carries an unsupported funding source ("%s") — remove it and confirm again.',
            $couponCode,
            $fundingSource !== '' ? $fundingSource : '(absent)',
        ));
    }
}
