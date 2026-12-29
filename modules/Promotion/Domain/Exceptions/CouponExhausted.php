<?php

declare(strict_types=1);

namespace Modules\Promotion\Domain\Exceptions;

use DomainException;

/**
 * Claim-time coupon exhaustion (audit MKT-001, wave 3): the redemption
 * recorder re-verified the usage limits INSIDE the confirm transaction
 * (coupon row lock + locking counts) and the coupon is exhausted there —
 * the checkout confirm-time evaluation raced another concurrent confirm.
 *
 * Thrown by RecordCouponRedemption inside the caller's open transaction;
 * ConfirmCheckout translates it into the buyer-safe CouponNoLongerValid
 * (the loud confirm-time refusal — the buyer removes the coupon or
 * restarts; the price never changes silently).
 *
 * @covers MKT-001
 */
final class CouponExhausted extends DomainException
{
    private function __construct(public readonly string $reason)
    {
        parent::__construct(sprintf('Coupon exhausted at claim time (%s).', $reason));
    }

    public static function globalExhausted(): self
    {
        return new self('global_exhausted');
    }

    public static function userExhausted(): self
    {
        return new self('user_exhausted');
    }

    /**
     * PM5-REM-02 (PM-AUD-05 PM5-PRO-03d): the claim re-validates the LOCKED
     * row — the coupon was deactivated between the buyer's evaluation and
     * the claim (ConfirmCheckout maps every CouponExhausted to the
     * buyer-safe CouponNoLongerValid, the loud confirm-time refusal).
     */
    public static function inactive(): self
    {
        return new self('inactive');
    }

    /**
     * PM5-REM-02 (PM-AUD-05 PM5-PRO-03d): the coupon's redemption window
     * closed between the buyer's evaluation and the claim.
     */
    public static function outOfWindow(): self
    {
        return new self('out_of_window');
    }
}
