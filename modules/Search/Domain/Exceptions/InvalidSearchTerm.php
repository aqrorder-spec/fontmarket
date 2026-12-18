<?php

declare(strict_types=1);

namespace Modules\Search\Domain\Exceptions;

use InvalidArgumentException;

/**
 * Invalid free-text search term (SRC-001 input floor).
 */
final class InvalidSearchTerm extends InvalidArgumentException
{
    public static function emptyTerm(): self
    {
        return new self('The search term is empty after sanitization.');
    }

    public static function tooLong(int $maxLength): self
    {
        return new self(sprintf('The search term must be at most %d characters.', $maxLength));
    }
}
