<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Exceptions;

use RuntimeException;

/**
 * Requested asset resource does not exist (404 semantics).
 *
 * @covers STR-001 STR-007
 */
final class AssetNotFound extends RuntimeException
{
    public static function forAsset(int $assetId): self
    {
        return new self(sprintf('Asset #%d was not found.', $assetId));
    }

    public static function forVersion(int $versionId): self
    {
        return new self(sprintf('Asset version #%d was not found.', $versionId));
    }

    public static function forUploadSession(int $sessionId): self
    {
        return new self(sprintf('Upload session #%d was not found.', $sessionId));
    }
}
