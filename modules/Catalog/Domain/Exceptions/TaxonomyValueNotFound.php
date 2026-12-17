<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Exceptions;

use Modules\Catalog\Domain\Enums\TaxonomyType;
use RuntimeException;

/**
 * Unknown taxonomy value (category/tag id) on the admin CRUD path (CAT-003).
 *
 * @covers CAT-003
 */
final class TaxonomyValueNotFound extends RuntimeException
{
    public static function forId(TaxonomyType $type, int $id): self
    {
        return new self(sprintf('%s #%d was not found.', ucfirst($type->label()), $id));
    }
}
