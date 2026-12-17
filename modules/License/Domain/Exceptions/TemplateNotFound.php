<?php

declare(strict_types=1);

namespace Modules\License\Domain\Exceptions;

use RuntimeException;

/**
 * Thrown when a license template id does not exist (LIC-001 admin flows:
 * update/deactivate target must exist; history is never silently invented).
 *
 * @covers LIC-001
 */
final class TemplateNotFound extends RuntimeException
{
    public static function forId(int $id): self
    {
        return new self(sprintf('License template #%d was not found.', $id));
    }
}
