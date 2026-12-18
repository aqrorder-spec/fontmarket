<?php

declare(strict_types=1);

namespace Modules\Creator\Domain\Exceptions;

use RuntimeException;

/**
 * Store slug already taken by another creator (CRT-002 unique-slug rule).
 * The DB unique index is the authoritative backstop; this exception is the
 * friendly domain-level signal raised by the use-case pre-check.
 *
 * @covers CRT-002
 */
final class StoreSlugTaken extends RuntimeException
{
    public static function forSlug(string $slug): self
    {
        return new self(sprintf('The store slug "%s" is already taken.', $slug));
    }
}
