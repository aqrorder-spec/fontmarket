<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Storage;

use RuntimeException;

/**
 * S3 transport failure (connect/TLS/timeout). The adapter maps this to
 * StorageAdapterException — fail-closed, never a fabricated object
 * read/write result.
 */
final class S3TransportFailure extends RuntimeException
{
    public static function forCurl(string $method, string $reason, int $errno, string $error): self
    {
        return new self(sprintf('S3 %s request failed (curl %d): %s', $method, $errno, $error));
    }

    public static function forSend(string $method, string $reason): self
    {
        return new self(sprintf('S3 %s request failed: %s', $method, $reason));
    }
}
