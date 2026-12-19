<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\Authorizer;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\State\TransitionGuard;
use Common\Time\Clock;
use Modules\Asset\Domain\Contracts\AssetRepositoryInterface;
use Modules\Asset\Domain\Contracts\AssetUploadSessionRepositoryInterface;
use Modules\Asset\Domain\Contracts\AssetValidatorInterface;
use Modules\Asset\Domain\Contracts\AssetVersionRepositoryInterface;
use Modules\Asset\Domain\Entities\Asset;
use Modules\Asset\Domain\Entities\AssetUploadSession;
use Modules\Asset\Domain\Entities\AssetVersion;
use Modules\Asset\Domain\Enums\UploadStatus;
use Modules\Asset\Domain\Events\AssetUploaded;
use Modules\Asset\Domain\Exceptions\AssetNotFound;
use Modules\Asset\Domain\Exceptions\AssetRejected;
use Modules\Asset\Domain\Exceptions\InvalidUploadState;
use Modules\Asset\Domain\State\UploadTransitions;
use Modules\Asset\Domain\ValueObjects\ValidationInput;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;

/**
 * Complete an upload session (PRD §11.2 route POST
 * /creator/assets/{id}/complete; STR-002/STR-004/STR-007).
 *
 * Machine walk: `initiated -> uploading -> uploaded` (transport gate) with
 * the PRD fail path `uploading -> failed` when the transport checks fail
 * (size/checksum mismatch). The version row does not exist yet on the
 * failed path — the bytes were never accepted.
 *
 * On success, the command:
 *   1. stages the received bytes at the session's server-generated
 *      quarantine-staging key (STR-002: client filenames never become keys);
 *   2. resolves the target asset row — the session's declared asset for the
 *      update flow, or a fresh draft row for a first upload;
 *   3. appends a NEW asset_versions row at `uploaded` carrying the quarantine
 *      key and the next sequential version_no (STR-007: updates append
 *      versions; the key of any past version is never touched);
 *   4. appends the `asset.uploaded` outbox event + audit record inside the
 *      SAME DB transaction (invariant 15).
 *
 * Retry semantics: a session stuck in `uploading` (e.g. a previous attempt
 * died mid-flight) may be completed again — the staging key is not a
 * version key, so re-staging it is safe. The quarantined -> scanning ->
 * validated -> ready tail is driven by ProcessUploadSession (STR-006:
 * nothing here makes the version usable).
 *
 * @covers STR-002 STR-004 STR-006 STR-007
 */
final class CompleteUploadSession
{
    public function __construct(
        private readonly AssetUploadSessionRepositoryInterface $sessions,
        private readonly AssetRepositoryInterface $assets,
        private readonly AssetVersionRepositoryInterface $versions,
        private readonly StorageAdapterInterface $storage,
        private readonly AssetValidatorInterface $validator,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param string $receivedBytesPath absolute local path of the received
     *                                   bytes (PHP upload temp file)
     *
     * @throws AuthorizationDeniedException actor lacks assets.upload / IDOR
     * @throws AssetNotFound                session does not exist for the actor
     * @throws InvalidUploadState          session not in a completable state
     * @throws AssetRejected               transport gate failed (size/checksum)
     *
     * @return AssetUploadSession stored session in `uploaded`
     */
    public function handle(
        ActorContext $actor,
        int $sessionId,
        string $receivedBytesPath,
    ): AssetUploadSession {
        Authorizer::forActor($actor)->requirePermission(Permissions::ASSETS_UPLOAD);

        $session = $this->sessions->findByIdForOwner($sessionId, (int) $actor->userId)
            ?? throw AssetNotFound::forUploadSession($sessionId);

        // ---- initiated -> uploading (bytes incoming; retry-tolerant) ------
        if ($session->status !== UploadStatus::UPLOADING) {
            $this->assertTransition($session, UploadStatus::UPLOADING);
            $session = $session->withStatus(UploadStatus::UPLOADING);
            $this->sessions->update($session);
        }

        // ---- Stage the bytes at the server-generated quarantine key -------
        $bytes = @file_get_contents($receivedBytesPath);

        if ($bytes === false || $bytes === '') {
            return $this->failTransport($session, ['received bytes could not be read']);
        }

        try {
            $this->storage->put($session->stagingKey->value, $bytes, 'application/octet-stream');
        } catch (\Throwable $exception) {
            return $this->failTransport($session, ['staging write failed: ' . $exception->getMessage()]);
        }

        // ---- Transport gate: size + checksum (STR-004) ---------------------
        $transport = $this->validator->checkTransport(new ValidationInput(
            bytes: $bytes,
            declaredSizeBytes: $session->declaredSizeBytes,
            declaredChecksum: $session->declaredChecksum,
            declaredContentType: null,
            extension: $session->stagingKey->extension(),
        ));

        if (! $transport->passed) {
            // PRD fail path: uploading -> failed (recorded, never publishable).
            return $this->failTransport($session, $transport->violations);
        }

        // ---- uploading -> uploaded (version row created) ------------------
        $this->assertTransition($session, UploadStatus::UPLOADED);

        $db = db_connect();
        $db->transBegin();

        try {
            $asset = $this->resolveAsset($session);

            $version = $this->versions->insert(AssetVersion::uploaded(
                assetId: (int) $asset->id,
                versionNo: $this->versions->nextVersionNumberFor((int) $asset->id),
                stagingKey: $session->stagingKey,
                uploadedBy: (int) $actor->userId,
                storageBucket: $this->storage->bucketName(),
            ));

            $session = $session
                ->withProduced(assetId: (int) $asset->id, versionId: (int) $version->id)
                ->withStatus(UploadStatus::UPLOADED);
            $this->sessions->update($session);

            // Outbox event + audit share the completion transaction (invariant 15).
            $this->outbox->append(new AssetUploaded(
                (int) $asset->id,
                (int) $version->id,
                $session->productId,
            ));

            $this->audit->record(
                'asset.uploaded',
                'asset_version',
                $version->id,
                [
                    'asset_id'        => $asset->id,
                    'asset_version_id' => $version->id,
                    'user_id'          => $actor->userId,
                    'correlation_id'   => $actor->correlationId,
                ],
            );

            $db->transCommit();

            return $session;
        } catch (\Throwable $exception) {
            $db->transRollback();

            // The session deliberately STAYS in `uploading`: pre-completion
            // sessions are retry/purge material (STR-005 cleanup seam), and
            // the machine owns no other fail edge from this state.
            throw $exception;
        }
    }

    /**
     * Resolve the target asset row: the session's declared asset (update
     * flow) or a fresh draft row (first upload).
     */
    private function resolveAsset(AssetUploadSession $session): Asset
    {
        if ($session->assetId !== null) {
            return $this->assets->findByIdForOwner($session->assetId, $session->userId)
                ?? throw AssetNotFound::forAsset($session->assetId);
        }

        return $this->assets->insert(Asset::draft(
            ownerId: $session->userId,
            assetClass: $session->finalClass,
            kind: $session->kind,
        ));
    }

    /**
     * `uploading -> failed` fail path with the recorded outcome reason
     * (STR-004: invalid size/checksum can never reach published state).
     *
     * @param list<string> $violations
     */
    private function failTransport(AssetUploadSession $session, array $violations): AssetUploadSession
    {
        $this->assertTransition($session, UploadStatus::FAILED);

        $failed = $session->withStatus(UploadStatus::FAILED, implode('; ', $violations));
        $this->sessions->update($failed);

        $this->audit->record(
            'asset.upload_failed',
            'asset_upload_session',
            $session->id,
            ['violations' => $violations, 'user_id' => $session->userId],
        );

        throw AssetRejected::atTransport($violations);
    }

    /**
     * Guarded transition helper (TransitionGuard through UploadTransitions).
     */
    private function assertTransition(AssetUploadSession $session, UploadStatus $to): void
    {
        try {
            TransitionGuard::assert(
                $session->status,
                $to,
                UploadTransitions::MAP,
                'asset upload session',
            );
        } catch (\Common\State\InvalidTransitionException $exception) {
            throw InvalidUploadState::fromTransitionFailure($exception);
        }
    }
}
