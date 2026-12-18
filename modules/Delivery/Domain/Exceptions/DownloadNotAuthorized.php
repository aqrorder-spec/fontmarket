<?php

declare(strict_types=1);

namespace Modules\Delivery\Domain\Exceptions;

/**
 * Download request denied (STR-008): no entitlement, revoked entitlement,
 * attempt-limit policy, or not-ready asset version. The command records
 * the denial row BEFORE throwing (denied AND recorded is the acceptance).
 *
 * Messages are internal-facing; buyer UI shows a stable, non-leaky
 * message (see DownloadsController).
 *
 * @covers STR-008
 */
final class DownloadNotAuthorized extends \RuntimeException
{
    public static function missingEntitlement(int $userId, int $assetVersionId): self
    {
        return new self(sprintf(
            'User #%d has no active entitlement covering asset version #%d (STR-008: denied and recorded).',
            $userId,
            $assetVersionId,
        ));
    }

    public static function revoked(int $entitlementId): self
    {
        return new self(sprintf(
            'Entitlement #%d is revoked; downloads are denied (STR-008: denied and recorded).',
            $entitlementId,
        ));
    }

    public static function limitReached(int $entitlementId, int $limit): self
    {
        return new self(sprintf(
            'Entitlement #%d reached the %d-per-24h download attempt limit (application-layer policy).',
            $entitlementId,
            $limit,
        ));
    }

    public static function notReady(int $assetVersionId): self
    {
        return new self(sprintf(
            'Asset version #%d is missing or not ready; downloads are denied (STR-004/STR-006).',
            $assetVersionId,
        ));
    }
}
