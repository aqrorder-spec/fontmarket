<?php

declare(strict_types=1);

namespace Modules\Promotion\Domain\Enums;

/**
 * Coupon discount discriminator (PRD §6.10 "Coupon percentage/fixed
 * amount"). Plain-backed enum (schema stays CHECK-free per baseline).
 *
 * @covers MKT-001
 */
enum DiscountType: string
{
    case PERCENTAGE = 'percentage';
    case FIXED = 'fixed';
}
