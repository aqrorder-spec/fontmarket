<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Scanning;

use RuntimeException;

/**
 * The ClamAV scanning engine could not complete a scan (unreachable,
 * timeout, protocol failure, size limits) — FAIL-CLOSED (owner
 * requirement: never silently skip scanning).
 *
 * The ProcessUploadSession command propagates this: the session STAYS
 * in the scanning stage (quarantine), the version can never reach
 * ready, and unscanned bytes can never be published or downloaded.
 */
final class ScannerUnavailable extends RuntimeException
{
    public static function unreachable(string $reason): self
    {
        return new self(sprintf('Antivirus engine unavailable — scan NOT completed: %s.', $reason));
    }

    public static function protocol(string $reason): self
    {
        return new self(sprintf('Antivirus engine protocol failure — scan NOT completed: %s.', $reason));
    }

    public static function stagingUnreadable(string $objectKey): self
    {
        return new self(sprintf(
            'Quarantined object "%s" could not be read for scanning — scan NOT completed.',
            $objectKey,
        ));
    }
}
