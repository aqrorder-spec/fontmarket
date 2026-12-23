<?php

declare(strict_types=1);

namespace Modules\Delivery\Application\Queries;

use Common\Time\Clock;
use Modules\Asset\Application\Contracts\EntitlementQueryInterface;
use Modules\Asset\Application\DTO\DownloadDecision;
use Modules\Delivery\Application\Contracts\DeliveryPolicyInterface;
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
 * see LicenseEntitlementProvider). SET-001 (wave 4): the attempt limit
 * is now the LIVE policy seam (DeliveryPolicyInterface — the persisted
 * Marketplace.downloadAttemptLimit, 0 = uncapped per catalog semantics;
 * unit lanes use fixed-value policy doubles; the pre-wave-4 frozen
 * constant posture lives on in the default implementation's fallback).
 *
 * @covers STR-008 STR-009
 */
final class EntitlementAuthorizationQuery implements EntitlementQueryInterface
{
    public function __construct(
        private readonly LicenseEntitlementQueryInterface $entitlements,
        private readonly DownloadGrantRepositoryInterface $grants,
        private readonly Clock $clock,
        private readonly DeliveryPolicyInterface $policy,
    ) {
    }

    /**
     * The LIVE attempt limit (policy seam read per evaluation — a dynamic
     * settings change takes effect without a process restart).
     */
    private function attemptLimit(): int
    {
        return $this->policy->downloadAttemptLimit();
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
        // issued-grant counter (uncapped while the limit is zero —
        // Marketplace.downloadAttemptLimit semantics; SET-001 wave 4:
        // the LIVE policy seam, read at evaluation time).
        $attemptLimit = $this->attemptLimit();

        if ($attemptLimit > 0) {
            $since  = $this->clock->now()->modify('-24 hours');
            $issued = $this->grants->countIssuedSince($entitlementId, $since);

            if ($issued >= $attemptLimit) {
                return DownloadDecision::denied('limit_reached');
            }

            return DownloadDecision::granted($entitlementId, max(0, $attemptLimit - $issued));
        }

        return DownloadDecision::granted($entitlementId, null);
    }
}
