<?php

declare(strict_types=1);

namespace Modules\Promotion\Domain\Exceptions;

use DomainException;

/**
 * Coupon evaluation refusal (PRD §6.10: "Setiap promo harus tervalidasi
 * server-side") — one exception carrying a machine reason so the buyer
 * surface and the tests can assert the EXACT refusal cause, never a
 * blanket error.
 *
 * Reasons align with the §6.10 rule set:
 *   not_found          — unknown code OR is_active = false (deliberately
 *                        indistinguishable; no coupon enumeration leak)
 *   not_started        — starts_at in the future
 *   expired            — ends_at in the past
 *   global_exhausted   — usage_limit_global reached (counted redemptions)
 *   user_exhausted     — usage_limit_per_user reached for this buyer
 *   below_min_cart     — order subtotal < min_cart_amount_minor
 *   no_eligible_lines  — no cart line carries an eligible license template
 *
 * @covers MKT-001 MKT-002
 */
final class InvalidCoupon extends DomainException
{
    public const REASON_NOT_FOUND        = 'not_found';
    public const REASON_NOT_STARTED      = 'not_started';
    public const REASON_EXPIRED          = 'expired';
    public const REASON_GLOBAL_EXHAUSTED = 'global_exhausted';
    public const REASON_USER_EXHAUSTED   = 'user_exhausted';
    public const REASON_BELOW_MIN_CART   = 'below_min_cart';
    public const REASON_NO_ELIGIBLE      = 'no_eligible_lines';

    private function __construct(public readonly string $reason)
    {
        parent::__construct(sprintf('Coupon refused: %s.', $reason));
    }

    public static function notFound(): self
    {
        return new self(self::REASON_NOT_FOUND);
    }

    public static function notStarted(): self
    {
        return new self(self::REASON_NOT_STARTED);
    }

    public static function expired(): self
    {
        return new self(self::REASON_EXPIRED);
    }

    public static function globalExhausted(): self
    {
        return new self(self::REASON_GLOBAL_EXHAUSTED);
    }

    public static function userExhausted(): self
    {
        return new self(self::REASON_USER_EXHAUSTED);
    }

    public static function belowMinCart(): self
    {
        return new self(self::REASON_BELOW_MIN_CART);
    }

    public static function noEligibleLines(): self
    {
        return new self(self::REASON_NO_ELIGIBLE);
    }
}
