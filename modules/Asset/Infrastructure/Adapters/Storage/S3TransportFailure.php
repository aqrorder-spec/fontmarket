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

    /**
     * S3-M03: the streaming transfer hit the in-flight byte cap and was
     * aborted (the counting write callback refused to buffer beyond the
     * cap). Distinct from every other transport failure: the adapter
     * re-surfaces this one as the typed
     * StorageSizeCapExceededException, not a generic read failure.
     */
    public static function forSizeCap(int $attemptedBytes, int $capBytes): self
    {
        $failure = new self(sprintf(
            'S3 streaming transfer aborted at the in-flight byte cap: %d bytes received against a %d bytes cap',
            $attemptedBytes,
            $capBytes,
        ));

        $failure->sizeCapped = true;

        return $failure;
    }

    /** S3-M03: true only for the in-flight size-cap aborts. */
    public function isSizeCap(): bool
    {
        return $this->sizeCapped;
    }

    private bool $sizeCapped = false;
}
