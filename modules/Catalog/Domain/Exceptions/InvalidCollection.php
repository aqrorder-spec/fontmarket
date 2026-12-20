<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Exceptions;

use RuntimeException;

/**
 * Collection curation rule violation (CAT-009): slug taken, product already
 * attached, product not attached on detach.
 *
 * @covers CAT-009
 */
final class InvalidCollection extends RuntimeException
{
    public static function slugTaken(string $slug): self
    {
        return new self(sprintf('Collection slug "%s" is already in use.', $slug));
    }

    public static function productAlreadyAttached(int $collectionId, int $productId): self
    {
        return new self(sprintf('Product #%d is already attached to collection #%d.', $productId, $collectionId));
    }

    public static function productNotAttached(int $collectionId, int $productId): self
    {
        return new self(sprintf('Product #%d is not attached to collection #%d.', $productId, $collectionId));
    }
}
