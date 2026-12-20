<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Exceptions;

use RuntimeException;

/**
 * Collection lookup miss (CAT-009 curation write path).
 *
 * @covers CAT-009
 */
final class CollectionNotFound extends RuntimeException
{
    public function __construct(int $collectionId)
    {
        parent::__construct(sprintf('Collection #%d was not found.', $collectionId));
    }
}
