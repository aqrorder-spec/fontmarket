<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\Authorizer;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Time\Clock;
use Modules\Asset\Application\Contracts\EntitlementQueryInterface;
use Modules\Asset\Application\DTO\TemporaryAccess;
use Modules\Asset\Domain\Contracts\AssetVersionRepositoryInterface;
use Modules\Asset\Domain\Exceptions\AssetNotFound;
use Modules\Asset\Domain\Exceptions\DownloadNotAuthorized;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;

/**
 * Download request pipeline — SEAM-LEVEL implementation of STR-008/STR-009
 * (PRD §6.8 download lifecycle: request -> authenticate -> authorize
 * entitlement -> evaluate policy -> issue temporary access -> record
 * result). The REAL delivery machinery (download_grants/download_events
 * tables, streaming, per-request validation) belongs to the Delivery
 * module — this command demonstrates the frozen seams so the Delivery
 * module can adopt them wholesale:
 *
 *   authenticate     — the ActorContext snapshot (never client claims);
 *   authorize        — EntitlementQueryInterface::authorizeDownload (the
 *                     Delivery module implements the frozen seam);
 *   evaluate policy — inside the same seam decision (limits/expiry);
 *   issue access    — StorageAdapterInterface::presign with a SHORT TTL,
 *                     or proxied (null URL) when the adapter cannot
 *                     presign (LocalFilesystemAdapter dev default);
 *   record result   — audit seam now (STR-009 minimum data: entitlement,
 *                     asset version, timestamp, result, risk metadata);
 *                     the Delivery module later writes download_events.
 *
 * Presigned-URL cautions are documented on EntitlementQueryInterface
 * (bearer credential until expiry; short TTL; server-held keys; limits at
 * the application layer) — this command follows them.
 *
 * NOT routed in the MVP (the /me/downloads/{entitlementId} surface of PRD
 * §11.2 is the Delivery/Account module's); the Delivery module is the
 * expected caller.
 *
 * @covers STR-008 STR-009
 */
final class RequestAssetDownload
{
    /**
     * Short TTL per PRD §6.8 ("Gunakan TTL singkat berdasarkan jenis asset
     * dan kebutuhan UX"). 5 minutes is the module default; per-asset-class
     * TTLs are PRD-silent — NEEDS_REVIEW at Delivery module adoption.
     */
    private const DOWNLOAD_TTL_SECONDS = 300;

    public function __construct(
        private readonly AssetVersionRepositoryInterface $versions,
        private readonly EntitlementQueryInterface $entitlements,
        private readonly StorageAdapterInterface $storage,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException actor is a guest / lacks downloads.request
     * @throws AssetNotFound                version does not exist or is not ready
     * @throws DownloadNotAuthorized        no entitlement / policy denial (recorded first)
     *
     * @return TemporaryAccess issued access (URL when presignable, proxied otherwise)
     */
    public function handle(ActorContext $actor, int $assetVersionId): TemporaryAccess
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::DOWNLOADS_REQUEST);

        $version = $this->versions->findById($assetVersionId)
            ?? throw AssetNotFound::forVersion($assetVersionId);

        if (! $version->isReady()) {
            throw new \InvalidArgumentException(
                'Only ready versions are downloadable (STR-004/STR-006).',
            );
        }

        $decision = $this->entitlements->authorizeDownload((int) $actor->userId, $assetVersionId);

        // STR-008: requests without entitlement are denied AND recorded
        // BEFORE the exception surfaces.
        if (! $decision->allowed) {
            $this->record($actor, $assetVersionId, null, $decision->reason ?? 'no_entitlement');

            throw DownloadNotAuthorized::missingEntitlement((int) $actor->userId, $assetVersionId);
        }

        $url = $this->storage->presign($version->objectKey->value, 'GET', self::DOWNLOAD_TTL_SECONDS);

        $this->record(
            $actor,
            $assetVersionId,
            $decision->entitlementId,
            $url === null ? 'proxied' : 'presigned',
        );

        return new TemporaryAccess(
            assetVersionId: $assetVersionId,
            url: $url,
            expiresAt: $this->clock->now()
                ->modify(sprintf('+%d seconds', self::DOWNLOAD_TTL_SECONDS))
                ->format('Y-m-d H:i:s'),
            entitlementId: (int) $decision->entitlementId,
        );
    }

    /**
     * STR-009 minimum-data recording through the audit seam (entitlement,
     * asset version, timestamp, result, reasonable risk metadata — user id
     * + correlation id as the risk-relevant actor metadata the MVP holds).
     */
    private function record(
        ActorContext $actor,
        int $assetVersionId,
        ?int $entitlementId,
        string $result,
    ): void {
        $this->audit->record(
            'asset.download_requested',
            'asset_version',
            $assetVersionId,
            [
                'entitlement_id'   => $entitlementId,
                'asset_version_id' => $assetVersionId,
                'user_id'          => $actor->userId,
                'result'           => $result,
                'correlation_id'   => $actor->correlationId,
                'occurred_at'      => $this->clock->nowString(),
            ],
        );
    }
}
