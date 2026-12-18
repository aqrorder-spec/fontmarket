<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Exceptions;

use RuntimeException;

/**
 * Product slug already used by another product (CAT-001; unique `slug`).
 *
 * @covers CAT-001
 */
final class ProductSlugTaken extends RuntimeException
{
    public static function forSlug(string $slug): self
    {
        return new self(sprintf('Product slug "%s" is already taken.', $slug));
    }
}
