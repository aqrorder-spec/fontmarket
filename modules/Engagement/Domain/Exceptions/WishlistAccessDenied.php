<?php

declare(strict_types=1);

namespace Modules\Engagement\Domain\Exceptions;

use RuntimeException;

/**
 * Thrown when a wishlist id does not exist, or when an existing private
 * wishlist is read by someone other than its owner (404-equivalent
 * posture on the public read path — existence of a private collection
 * is never leaked).
 *
 * @covers ENG-004
 */
final class WishlistAccessDenied extends RuntimeException
{
    public static function forId(int $id): self
    {
        return new self(sprintf('Wishlist #%d was not found.', $id));
    }

    public static function notOwner(): self
    {
        return new self('Only the wishlist owner may perform this action.');
    }
}
