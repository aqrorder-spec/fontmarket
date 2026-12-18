<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Storage;

/**
 * Presigned-URL issuance is unavailable with the bound adapter (STR-003
 * SHOULD seam): the LocalFilesystemAdapter cannot presign, and the
 * S3SigV4UnavailableAdapter placeholder refuses until an AWS-SDK-backed
 * implementation is owner-deployed (NEEDS_REVIEW).
 *
 * Callers fall back to the app-mediated/proxied posture (bytes through
 * the server) — never a weaker security posture.
 *
 * @covers STR-003
 */
final class PresignUnavailable extends StorageAdapterException
{
    public static function forAdapter(string $adapter): self
    {
        return new self(sprintf(
            'Adapter "%s" cannot issue presigned URLs (STR-003 seam; owner-deployed S3 adapter required).',
            $adapter,
        ));
    }
}
