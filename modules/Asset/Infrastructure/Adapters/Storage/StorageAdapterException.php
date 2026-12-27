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

    /** Real-adapter configuration posture failure (ADR-0022 fail-closed). */
    public static function configurationMissing(string $reason): self
    {
        return new self(sprintf('Storage adapter configuration is incomplete: %s.', $reason));
    }

    /**
     * Real-adapter endpoint contract failure (HARN-08 fail-closed):
     * the endpoint override must be a bare canonical host[:port].
     */
    public static function endpointNotCanonical(string $endpoint): self
    {
        return new self(sprintf(
            'Storage adapter endpoint "%s" is not a canonical bare host[:port] target (scheme, path, query, fragment, userinfo, and whitespace are rejected — the adapter prefixes its own scheme onto the raw host string; HARN-08).',
            $endpoint,
        ));
    }

    /** Transport-level failure surfaced through the adapter seam. */
    public static function transportFailure(string $reason): self
    {
        return new self(sprintf('Storage transport failure: %s.', $reason));
    }
}

    /**
     * S3-M03: the typed size-cap refusal (see StorageSizeCapExceededException).
     * Used BOTH pre-download (the bounded materialization's HEAD-first
     * guard) and in-flight (readToStream()'s aborting byte cap).
     */
    public static function sizeCapExceeded(string $objectKey, int $capBytes): StorageSizeCapExceededException
    {
        return new StorageSizeCapExceededException(sprintf(
            'Object "%s" exceeds the %d bytes cap — the transfer is refused (S3-M03 bounded streaming).',
            $objectKey,
            $capBytes,
        ));
    }

    /**
     * S3-M03: the per-process bounded workspace's concurrency refusal —
     * a caller that never releases materialized temp files cannot leak
     * an unbounded number of them; the budget fails closed.
     */
    public static function materializationLimit(int $maxConcurrentFiles): self
    {
        return new self(sprintf(
            'The materialization concurrency budget is exhausted: %d file(s) are outstanding — release one before materializing again (S3-M03).',
            $maxConcurrentFiles,
        ));
    }
