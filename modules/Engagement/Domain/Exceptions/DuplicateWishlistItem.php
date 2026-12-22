<?php

declare(strict_types=1);

namespace Modules\Engagement\Domain\Exceptions;

use DomainException;

/**
 * Duplicate wishlist item (ADR-0026 §7: UNIQUE(wishlist_id, product_id)
 * — the pre-insert check is advisory; the constraint race surfaces as
 * this conflict).
 *
 * @covers ENG-005
 */
final class DuplicateWishlistItem extends DomainException
{
    public static function forPair(int $wishlistId, int $productId): self
    {
        return new self(sprintf(
            'Product #%d is already on wishlist #%d.',
            $productId,
            $wishlistId,
        ));
    }
}
