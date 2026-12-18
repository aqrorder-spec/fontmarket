<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Exceptions;

use RuntimeException;

/**
 * Unknown product id (404 semantics on read paths).
 *
 * @covers CAT-001
 */
final class ProductNotFound extends RuntimeException
{
    public static function forId(int $id): self
    {
        return new self(sprintf('Product #%d was not found.', $id));
    }

    public static function forSlug(string $slug): self
    {
        return new self(sprintf('Product "%s" was not found.', $slug));
    }
}
