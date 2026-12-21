<?php

declare(strict_types=1);

namespace Modules\Promotion\Domain\Exceptions;

use DomainException;

/**
 * Admin authoring conflict: the coupon code is already in use
 * (UNIQUE constraint surface — thrown by the create/update commands,
 * distinct from buyer-side evaluation refusals in InvalidCoupon).
 *
 * @covers MKT-001
 */
final class DuplicateCoupon extends DomainException
{
    public static function codeTaken(string $code): self
    {
        return new self(sprintf('Coupon code "%s" is already in use.', $code));
    }
}
