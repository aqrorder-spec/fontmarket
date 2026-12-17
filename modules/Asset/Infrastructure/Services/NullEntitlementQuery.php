<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Services;

use Modules\Asset\Application\Contracts\EntitlementQueryInterface;
use Modules\Asset\Application\DTO\DownloadDecision;

/**
 * Fail-closed entitlement query placeholder (STR-008 seam).
 *
 * Until the Delivery module implements EntitlementQueryInterface against
 * the real entitlements table, every download authorization is DENIED
 * with reason 'entitlement_service_unavailable' — the module never
 * releases private master bytes on the strength of a missing dependency
 * (fail-closed posture; PRD §6.8: "Request tanpa entitlement ditolak").
 *
 * The RequestAssetDownload command records each denial through the audit
 * seam (STR-008 acceptance) before the typed exception surfaces.
 *
 * @covers STR-008 STR-009
 */
final class NullEntitlementQuery implements EntitlementQueryInterface
{
    public function authorizeDownload(int $userId, int $assetVersionId): DownloadDecision
    {
        return DownloadDecision::denied('entitlement_service_unavailable');
    }
}
