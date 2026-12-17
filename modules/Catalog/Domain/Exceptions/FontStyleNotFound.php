<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Exceptions;

use RuntimeException;

/**
 * Unknown font style id (CAT-002).
 *
 * @covers CAT-002
 */
final class FontStyleNotFound extends RuntimeException
{
    public static function forId(int $id): self
    {
        return new self(sprintf('Font style #%d was not found.', $id));
    }

    public static function notInFamily(int $styleId, int $familyId): self
    {
        return new self(sprintf('Font style #%d does not belong to font family #%d.', $styleId, $familyId));
    }
}
