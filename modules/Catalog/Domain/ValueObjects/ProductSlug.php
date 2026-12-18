<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\ValueObjects;

use InvalidArgumentException;

/**
 * URL-safe product slug value object (CAT-001; CONVENTIONS: unique `slug`).
 *
 * Lowercase letters, digits and single dashes; globally unique across the
 * products table (uniqueness enforced by the repository + unique index,
 * format enforced here).
 *
 * @covers CAT-001
 */
final class ProductSlug
{
    public const MAX_LENGTH = 191;

    private function __construct(public readonly string $value)
    {
        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $value) !== 1
            || strlen($value) > self::MAX_LENGTH
        ) {
            throw new InvalidArgumentException(sprintf('Product slug "%s" is not url-safe.', $value));
        }
    }

    public static function fromString(string $value): self
    {
        return new self($value);
    }

    public static function isValid(string $value): bool
    {
        return preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $value) === 1
            && strlen($value) <= self::MAX_LENGTH
            && $value !== '';
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
