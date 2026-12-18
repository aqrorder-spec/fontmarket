<?php

declare(strict_types=1);

namespace Modules\Search\Domain\Exceptions;

use InvalidArgumentException;

/**
 * Invalid structured filter input (SRC-002 input floor; CAT-003: filters
 * only accept valid values).
 */
final class InvalidSearchFilter extends InvalidArgumentException
{
    public static function unknownClassification(string $value): self
    {
        return new self(sprintf('Classification "%s" is not an allowed value.', $value));
    }

    public static function invalidSlug(string $value): self
    {
        return new self(sprintf('"%s" is not a valid taxonomy slug.', $value));
    }

    public static function invalidPriceValue(string $field): self
    {
        return new self(sprintf('"%s" must be a non-negative integer amount in minor units.', $field));
    }

    public static function invalidPriceRange(int $min, int $max): self
    {
        return new self(sprintf('Price range is inverted: min (%d) is greater than max (%d).', $min, $max));
    }
}
