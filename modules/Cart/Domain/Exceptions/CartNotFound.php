<?php

declare(strict_types=1);

namespace Modules\Cart\Domain\Exceptions;

use RuntimeException;

/**
 * Cart row absent for a user (404-ish semantics on read paths).
 *
 * @covers CHK-001
 */
final class CartNotFound extends RuntimeException
{
    public static function forUser(int $userId): self
    {
        return new self(sprintf('No cart exists for user #%d.', $userId));
    }
}
