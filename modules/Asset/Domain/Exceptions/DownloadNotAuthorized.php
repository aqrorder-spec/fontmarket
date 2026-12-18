<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Exceptions;

use RuntimeException;

/**
 * Download request without a valid entitlement (STR-008).
 *
 * The use case records the denial BEFORE throwing (STR-008 acceptance:
 * "request tanpa entitlement ditolak DAN dicatat") — recording happens via
 * the shared audit seam until the Delivery module's download_events table
 * lands (PRD §10.3).
 *
 * @covers STR-008
 */
final class DownloadNotAuthorized extends RuntimeException
{
    public static function missingEntitlement(int $userId, int $assetVersionId): self
    {
        return new self(sprintf(
            'User #%d holds no entitlement covering asset version #%d.',
            $userId,
            $assetVersionId,
        ));
    }

    public static function policyDenied(string $reason): self
    {
        return new self(sprintf('Download policy denied the request: %s', $reason));
    }
}
