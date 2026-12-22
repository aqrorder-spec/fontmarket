<?php

declare(strict_types=1);

namespace Modules\Engagement\Domain\Exceptions;

use DomainException;

/**
 * Product-floor refusal for wishlist adds (ADR-0026 §7): the product id
 * is unknown or not published — a wishlist never carries a reference to
 * a product that is not eligible for display.
 *
 * @covers ENG-005
 */
final class ProductNotWishListable extends DomainException
{
    public static function forId(int $productId): self
    {
        return new self(sprintf('Product #%d is not available for wishlists.', $productId));
    }
}
