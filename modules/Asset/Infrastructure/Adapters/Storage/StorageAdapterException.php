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
