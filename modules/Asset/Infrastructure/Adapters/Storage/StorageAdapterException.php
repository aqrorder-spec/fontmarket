<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Storage;

use RuntimeException;

/**
 * Storage adapter failure (transport/IO layer; surfaced as 5xx semantics).
 *
 * @covers STR-001 STR-007
 */
class StorageAdapterException extends RuntimeException
{
    public static function writeFailed(string $objectKey, string $reason): self
    {
        return new self(sprintf('Storage write failed for "%s": %s.', $objectKey, $reason));
    }

    public static function readFailed(string $objectKey, string $reason): self
    {
        return new self(sprintf('Storage read failed for "%s": %s.', $objectKey, $reason));
    }

    public static function malformedKey(string $objectKey): self
    {
        return new self(sprintf('Refusing unsafe object key "%s".', $objectKey));
    }

    public static function missingObject(string $objectKey): self
    {
        return new self(sprintf('Object "%s" does not exist.', $objectKey));
    }
}
