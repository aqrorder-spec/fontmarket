<?php

declare(strict_types=1);

namespace Modules\Delivery\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\Identity\OpaqueId;
use Common\Time\Clock;
use Modules\Analytics\Config\Services as AnalyticsServices;
use Modules\Asset\Application\Contracts\EntitlementQueryInterface;
use Modules\Asset\Application\DTO\TemporaryAccess;
use Modules\Asset\Domain\Contracts\AssetVersionRepositoryInterface;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;
use Modules\Asset\Infrastructure\Adapters\Storage\S3PresignedAdapterInterface;
use Modules\Delivery\Application\Contracts\ProductTitleQueryInterface;
use Modules\Delivery\Domain\ValueObjects\DownloadFilenamePolicy;
use Modules\Delivery\Application\Contracts\DeliveryPolicyInterface;
use Modules\Delivery\Config\DeliveryRules;
use Modules\Delivery\Domain\Contracts\DownloadEventRepositoryInterface;
use Modules\Delivery\Domain\Contracts\DownloadGrantRepositoryInterface;
use Modules\Delivery\Domain\Entities\DownloadEvent;
use Modules\Delivery\Domain\Entities\DownloadGrant;
use Modules\Delivery\Domain\Events\DownloadCompleted;
use Modules\Delivery\Domain\Events\DownloadRequested;
use Modules\Delivery\Domain\Exceptions\DownloadNotAuthorized;
use Modules\License\Application\Contracts\EntitlementQueryInterface as LicenseEntitlementQueryInterface;
use Throwable;

/**
 * Download request pipeline — the STR-008/STR-009 use case (PRD §6.8
 * download lifecycle: request -> authenticate -> authorize entitlement ->
 * evaluate policy -> issue temporary access -> record result):
 *
 *   authenticate     — the ActorContext snapshot (never client claims);
 *   authorize        — License's findForBuyer read (ownership + status);
 *   evaluate policy  — EntitlementAuthorizationQuery (the frozen Asset
 *                      seam implemented by Delivery: attempt limits at
 *                      the application layer, server-side counters);
 *   issue access     — storage presign with the SHORT TTL, or proxied
 *                      (null URL) when the adapter cannot presign — the
 *                      proxied posture is the PRD-recommended delivery
 *                      mechanism for strict one-time/revocable access;
 *   record result    — download_events row per outcome (denied BEFORE the
 *                      throw — STR-008 acceptance) + download_grants row +
 *                      outbox events + audit row, the grant insert and the
 *                      granted event sharing ONE db transaction (License
 *                      IssueEntitlementsForOrder caller-owned-transaction
 *                      pattern).
 *
 * Presigned URLs are bearer credentials: the URL is returned to the buyer
 * (redirect target) but NEVER persisted into logs/audit/payloads
 * (PRD §6.12 log redaction); object keys stay server-held.
 *
 * @covers STR-008 STR-009
 */
final class RequestDownload
{
    public function __construct(
        private readonly DownloadGrantRepositoryInterface $grants,
        private readonly DownloadEventRepositoryInterface $events,
        private readonly EntitlementQueryInterface $authorization,
        private readonly LicenseEntitlementQueryInterface $entitlements,
        private readonly AssetVersionRepositoryInterface $versions,
        private readonly StorageAdapterInterface $storage,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
        private readonly DeliveryPolicyInterface $policy,
        private readonly ?ProductTitleQueryInterface $titleQuery = null,
    ) {
    }

    /**
     * @throws \Common\Authorization\AuthorizationDeniedException actor lacks downloads.request
     * @throws DownloadNotAuthorized                                   no entitlement / revoked / limit / not ready (denied AND recorded first)
     *
     * @return TemporaryAccess issued access (presigned URL when the adapter can sign, proxied otherwise)
     */
    public function handle(ActorContext $actor, int $entitlementId): TemporaryAccess
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::DOWNLOADS_REQUEST);

        $userId = (int) $actor->userId;

        // -- authorize: the buyer's OWN entitlement (buyer-scoped read) ----
        $entitlement = $this->entitlements->findForBuyer($userId, $entitlementId);

        // STR-008: requests WITHOUT entitlement are DENIED AND RECORDED
        // before the exception surfaces.
        if ($entitlement === null) {
            $this->events->append(DownloadEvent::record(
                null,
                null,
                $userId,
                null,
                DownloadEvent::RESULT_DENIED,
                'no_entitlement',
                $actor->correlationId,
            ));
            $this->noteDownloadFailed($actor, null, null, 'no_entitlement');

            throw DownloadNotAuthorized::missingEntitlement($userId, $entitlementId);
        }

        if ($entitlement->status === 'revoked') {
            $this->events->append(DownloadEvent::record(
                null,
                $entitlementId,
                $userId,
                $entitlement->assetVersionId,
                DownloadEvent::RESULT_DENIED,
                'revoked',
                $actor->correlationId,
            ));
            $this->noteDownloadFailed($actor, $entitlementId, $entitlement->assetVersionId, 'revoked');

            throw DownloadNotAuthorized::revoked($entitlementId);
        }

        // -- resolve the server-held target: ready asset version ----------
        $assetVersionId = $entitlement->assetVersionId;

        if ($assetVersionId === null) {
            $this->events->append(DownloadEvent::record(
                null,
                $entitlementId,
                $userId,
                null,
                DownloadEvent::RESULT_DENIED,
                'not_ready',
                $actor->correlationId,
            ));
            $this->noteDownloadFailed($actor, $entitlementId, null, 'not_ready');

            throw DownloadNotAuthorized::notReady(0);
        }

        $version = $this->versions->findById($assetVersionId);

        if ($version === null || ! $version->isReady()) {
            $this->events->append(DownloadEvent::record(
                null,
                $entitlementId,
                $userId,
                $assetVersionId,
                DownloadEvent::RESULT_DENIED,
                'not_ready',
                $actor->correlationId,
            ));
            $this->noteDownloadFailed($actor, $entitlementId, $assetVersionId, 'not_ready');

            throw DownloadNotAuthorized::notReady($assetVersionId);
        }

        // -- evaluate policy + authorize the download (frozen seam) -------
        $decision = $this->authorization->authorizeDownload($userId, $assetVersionId);

        if (! $decision->allowed) {
            $this->events->append(DownloadEvent::record(
                null,
                $entitlementId,
                $userId,
                $assetVersionId,
                DownloadEvent::RESULT_DENIED,
                $decision->reason ?? 'no_entitlement',
                $actor->correlationId,
            ));

            if ($decision->reason === 'limit_reached') {
                $this->noteDownloadFailed($actor, $entitlementId, $assetVersionId, 'limit_reached');
                throw DownloadNotAuthorized::limitReached($entitlementId, $this->policy->downloadAttemptLimit());
            }

            $this->noteDownloadFailed($actor, $entitlementId, $assetVersionId, $decision->reason ?? 'no_entitlement');
            throw DownloadNotAuthorized::missingEntitlement($userId, $assetVersionId);
        }

        // -- issue temporary access (short TTL; presigned or proxied) ------
        // SET-001 (wave 4): the LIVE Marketplace.downloadUrlTtlSeconds
        // policy (30..3600 catalog bounds) replaces the frozen constant.
        $ttl       = $this->policy->downloadUrlTtlSeconds();
        $expiresAt = $this->clock->now()->modify(sprintf('+%d seconds', $ttl));

        // S3-M08 (AST-S3-08): the presigned GET carries the RESPONSE
        // OVERRIDES — the attachment disposition with the SAFE policy
        // filename, the validated version MIME, the private cache posture
        // — as SIGNED S3 query parameters. The proxied fallback keeps the
        // frozen presign() path (the controller sets the same headers).
        $url = null;

        if ($this->storage instanceof S3PresignedAdapterInterface) {
            $displayName = $this->titleQuery?->displayNameForVersion($assetVersionId);

            $filename = DownloadFilenamePolicy::for(
                $displayName,
                (int) $version->id,
                $version->objectKey->extension(),
            );

            $url = $this->storage->presignDownload($version->objectKey->value, $ttl, [
                'response-content-disposition' => 'attachment; filename="' . $filename . '"',
                'response-content-type'         => $version->contentType ?? 'application/octet-stream',
                'response-cache-control'        => 'private, max-age=0, must-revalidate',
            ])['url'];
        }

        if ($url === null) {
            $url = $this->storage->presign($version->objectKey->value, 'GET', $ttl);
        }

        // AST-DC-07 (batch C, audit prompt item DEL-002): the presigned URL
        // is a BEARER credential — it returns to the buyer as the redirect
        // target (TemporaryAccess) and is NEVER persisted. The grant row
        // carries mode + expiry only: nothing reads the URL (redemption
        // resolves from object_key), so storing it was pure
        // credential-at-rest exposure on any DB read/backup/leak.
        $grant = DownloadGrant::issue(
            'DG-' . OpaqueId::generate(),
            $entitlementId,
            $userId,
            $assetVersionId,
            $version->objectKey->value,
            $url === null ? 'proxied' : 'presigned',
            null,
            $expiresAt->format('Y-m-d H:i:s'),
        );

        // -- record result: grant + granted event in ONE db transaction --
        $db = db();
        $db->transStart();

        try {
            $stored = $this->grants->insert($grant);

            $this->events->append(DownloadEvent::record(
                $stored->id,
                $entitlementId,
                $userId,
                $assetVersionId,
                DownloadEvent::RESULT_GRANTED,
                null,
                $actor->correlationId,
            ));

            // Transactional outbox (invariant 15): both events ride the
            // same transaction as the grant row.
            $this->outbox->append(new DownloadRequested(
                $userId,
                $entitlementId,
                $assetVersionId,
                'granted',
                null,
                $this->clock->now(),
            ));

            $this->outbox->append(new DownloadCompleted(
                $stored->grantRef,
                $entitlementId,
                $userId,
                $assetVersionId,
                $grant->deliveryMode,
                $this->clock->now(),
            ));

            $db->transComplete();
        } catch (Throwable $failure) {
            $db->transRollback();

            throw $failure;
        }

        // STR-009 audit trail — WITHOUT the presigned URL (bearer
        // credential; PRD §6.12 log redaction).
        $this->audit->record(
            'delivery.download_granted',
            'download_grant',
            $stored->id,
            [
                'entitlement_id'  => $entitlementId,
                'asset_version_id' => $assetVersionId,
                'buyer_id'        => $userId,
                'delivery_mode'   => $grant->deliveryMode,
                'expires_at'      => $expiresAt->format('Y-m-d H:i:s'),
                'correlation_id'  => $actor->correlationId,
            ],
        );

        return new TemporaryAccess(
            assetVersionId: $assetVersionId,
            url: $url,
            expiresAt: $expiresAt->format('Y-m-d H:i:s'),
            entitlementId: $entitlementId,
        );
    }

    /**
     * STR-008 §6.12 analytics: every DENIED download arm records the minimum
     * name delivery.download_failed through the cross-module direct-record
     * seam BEFORE the exception surfaces. Best-effort by contract — the
     * recorder never throws into callers; the guard here is belt-and-braces
     * (the storefront denial path must never 500 because analytics hiccuped).
     * Pseudonymous payload only: ids + reason; NEVER the presigned URL
     * (PRD §6.12 redaction).
     */
    private function noteDownloadFailed(ActorContext $actor, ?int $entitlementId, ?int $assetVersionId, string $reason): void
    {
        try {
            AnalyticsServices::analyticsRecorder()->record('delivery.download_failed', (int) $actor->userId, [
                'entitlement_id'   => $entitlementId,
                'asset_version_id' => $assetVersionId,
                'reason'           => $reason,
            ]);
        } catch (\Throwable $e) {
            log_message('error', '[analytics] record failed: ' . $e->getMessage());
        }
    }
}
