<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Exceptions;

use Modules\Catalog\Domain\Enums\TaxonomyType;
use RuntimeException;

/**
 * Taxonomy value is invalid for product assignment: unknown id or not
 * active (CAT-003 acceptance: filters and assignments only use valid/active
 * values — inactive values never enter a product mapping).
 *
 * @covers CAT-003
 */
final class InvalidTaxonomyValue extends RuntimeException
{
    /** @param list<int> $ids */
    public static function inactiveOrUnknown(TaxonomyType $type, array $ids): self
    {
        return new self(sprintf(
            'These %s values are unknown or inactive: [%s].',
            $type->label(),
            implode(', ', $ids),
        ));
    }

    public static function slugTaken(TaxonomyType $type, string $slug): self
    {
        return new self(sprintf('%s slug "%s" is already taken.', ucfirst($type->label()), $slug));
    }
}
