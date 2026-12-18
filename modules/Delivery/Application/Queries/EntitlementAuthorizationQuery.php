<?php

declare(strict_types=1);

namespace Modules\Delivery\Application\Queries;

use Common\Time\Clock;
use Modules\Asset\Application\Contracts\EntitlementQueryInterface;
use Modules\Asset\Application\DTO\DownloadDecision;
use Modules\Delivery\Config\DeliveryRules;
use Modules\Delivery\Domain\Contracts\DownloadGrantRepositoryInterface;
use Modules\License\Application\Contracts\EntitlementQueryInterface as LicenseEntitlementQueryInterface;

/**
 * STR-008/STR-009 authorization step — THE implementation of Asset's
 * frozen seam (EntitlementQueryInterface::authorizeDownload; PRD §8.3
 * "perubahan state lintas modul melalui Application Contract").
 *
 * Pipeline (PRD §6.8 steps 3-4):
 *   authorize entitlement — License's buyer-scoped
 *     findActiveForAssetVersion read: no ACTIVE entitlement covering the
 *     asset version -> denied('no_entitlement') (the caller must record
 *     the denial — STR-008);
 *   evaluate policy — download attempt limit as an APPLICATION-LAYER
 *     concern: the grant counter lives in Delivery's download_grants
 *     table and is evaluated here, never in the client, never in the URL.
 *
 * Denials are ANSWERED, never thrown: the seam's contract is a decision
 * object (a missing License module is a wiring fault and does throw from
 * the guarded provider — that is not a denial).
 *
 * The License query is injected by Infrastructure (guarded provider —
 * see LicenseEntitlementProvider); the attempt-limit parameter defaults
 * to DeliveryRules::DOWNLOAD_ATTEMPT_LIMIT and exists for tests + TBD
 * policy experimentation (PRD §13.2 Marketplace.downloadAttemptLimit).
 *
 * @covers STR-008 STR-009
 */
final class EntitlementAuthorizationQuery implements EntitlementQueryInterface
{
    public function __construct(
        private readonly LicenseEntitlementQueryInterface $entitlements,
        private readonly DownloadGrantRepositoryInterface $grants,
        private readonly Clock $clock,
        private readonly int $attemptLimit = DeliveryRules::DOWNLOAD_ATTEMPT_LIMIT,
    ) {
    }

    public function authorizeDownload(int $userId, int $assetVersionId): DownloadDecision
    {
        // Step 3: authorize entitlement (buyer-scoped ACTIVE read).
        $entitlement = $this->entitlements->findActiveForAssetVersion($userId, $assetVersionId);

        if ($entitlement === null) {
            return DownloadDecision::denied('no_entitlement');
        }

        $entitlementId = (int) $entitlement->id;

        // Step 4: evaluate policy — 24h rolling attempt window over the
        // issued-grant counter (uncapped while the limit is negative).
        if ($this->attemptLimit > 0) {
            $since  = $this->clock->now()->modify('-24 hours');
            $issued = $this->grants->countIssuedSince($entitlementId, $since);

            if ($issued >= $this->attemptLimit) {
                return DownloadDecision::denied('limit_reached');
            }

            return DownloadDecision::granted($entitlementId, max(0, $this->attemptLimit - $issued));
        }

        return DownloadDecision::granted($entitlementId, null);
    }
}
