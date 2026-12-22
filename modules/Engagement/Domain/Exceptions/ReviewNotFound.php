<?php

declare(strict_types=1);

namespace Modules\Engagement\Domain\Exceptions;

use RuntimeException;

/**
 * Thrown when a review id does not exist or is not visible to the
 * calling scope (ENG flows: the target must exist — and for
 * self-service reads, resolve through the caller's own scope; history
 * is never silently invented).
 *
 * @covers ENG-001
 */
final class ReviewNotFound extends RuntimeException
{
    public static function forId(int $id): self
    {
        return new self(sprintf('Review #%d was not found.', $id));
    }
}
