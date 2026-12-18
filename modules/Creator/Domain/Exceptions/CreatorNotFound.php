<?php

declare(strict_types=1);

namespace Modules\Creator\Domain\Exceptions;

use RuntimeException;

/**
 * Requested creator resource does not exist (404 semantics).
 *
 * @covers CRT-001 CRT-003
 */
final class CreatorNotFound extends RuntimeException
{
    public static function forApplication(int $applicationId): self
    {
        return new self(sprintf('Creator application #%d was not found.', $applicationId));
    }

    public static function forStoreOfUser(int $userId): self
    {
        return new self(sprintf('No creator store exists for user #%d yet.', $userId));
    }

    public static function forStoreId(int $storeId): self
    {
        return new self(sprintf('Creator store #%d was not found.', $storeId));
    }
}
