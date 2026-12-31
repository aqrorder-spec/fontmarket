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
use Common\Tx\AtomicTransaction;
use Modules\Asset\Domain\Contracts\AssetCleanupJobRepositoryInterface;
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
use Modules\Asset\Domain\Exceptions\UploadTransitionConflict;
use Modules\Asset\Domain\State\UploadTransitions;
use Modules\Asset\Domain\ValueObjects\FileValidationInput;
use Modules\Asset\Domain\ValueObjects\ObjectKey;
use Modules\Asset\Domain\ValueObjects\ValidationResult;
use Modules\Asset\Domain\ValueObjects\ValidationInput;
use Common\Identity\OpaqueId;
use Modules\Asset\Config\AssetRules;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;

/**
 * Complete an upload session (PRD §11.2 route POST
 * /creator/assets/{id}/complete; STR-002/STR-004/STR-007; S3-M02).
 *
 * Machine walk: `initiated -> uploading -> uploaded` (transport gate) with
 * the PRD fail path `uploading -> failed` when the transport checks fail
 * (size/checksum mismatch). The version row does not exist yet on the
 * failed path — the bytes were never accepted.
 *
 * TWO byte-delivery modes (S3-M02, AST-S3-01):
 *   - PROXIED  ($receivedBytesPath): the classic multipart path — PHP
 *     reads the upload temp file and stages it (retained for the
 *     local/proxied adapter posture that cannot presign);
 *   - DIRECT   ($receivedBytesPath = null): the browser already PUT the
 *     bytes to the staging key through the presigned capability — the
 *     command verifies the STORED object (existence, size through the
 *     sizeBytes() HEAD seam BEFORE any byte read, then the measured
 *     checksum) and never proxies the binary through application memory.
 *
 * SEALING (S3-M02, AST-S3-04): once the transport gate passes, the
 * verified bytes are COPIED to a NEW server-minted quarantine key and the
 * version row anchors THAT sealed key — never the mutable staging key a
 * still-live presigned URL points at. The staging object is deleted
 * best-effort AFTER the commit (a failure/leftover is an orphan recorded
 * for the S3-M09 reconciliation, never a lost anchor: the sealed key is
 * the version's anchor and the staging delete happens after the row
 * exists — the row-first-purge lesson from AST-S3-07 runs the OTHER way
 * here).
 *
 * On success, the command:
 *   1. stages (proxied) or verifies (direct) the bytes at the session's
 *      server-generated quarantine-staging key (STR-002: client
 *      filenames never become keys);
 *   2. seals the verified bytes under a fresh quarantine key;
 *   3. resolves the target asset row — the session's declared asset for the
 *      update flow, or a fresh draft row for a first upload;
 *   4. appends a NEW asset_versions row at `uploaded` carrying the SEALED
 *      key and the next sequential version_no (STR-007: updates append
 *      versions; the key of any past version is never touched);
 *   5. appends the `asset.uploaded` outbox event + audit record inside the
 *      SAME DB transaction (invariant 15);
 *   6. deletes the staging object best-effort (post-commit; the leftover
 *      is the S3-M09 reconciliation input).
 *
 * Retry semantics: a session stuck in `uploading` (e.g. a previous attempt
 * died mid-flight) may be completed again — the staging key is not a
 * version key, so re-staging it is safe, and a transaction that rolled
 * back left the staging object in place (the seal copy is pre-commit, the
 * staging delete is post-commit). An EXPIRED session is refused
 * up front (AST-DC-08: the TTL contract is enforced on the write path,
 * not only by the purge seam — the row is left untouched as purge
 * material). The quarantined -> scanning -> validated -> ready tail is
 * driven by ProcessUploadSession (STR-006: nothing here makes the version
 * usable).
 *
 * @covers STR-002 STR-004 STR-006 STR-007 S3-M02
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
        private readonly ?AssetCleanupJobRepositoryInterface $cleanupJobs = null,
    ) {
    }

    /**
     * @param string|null $receivedBytesPath absolute local path of the
     *                                        received bytes (PHP upload temp
     *                                        file) — NULL for the DIRECT
     *                                        mode (bytes already staged
     *                                        through the presigned PUT)
     *
     * @throws AuthorizationDeniedException actor lacks assets.upload / IDOR
     * @throws AssetNotFound                session does not exist for the actor
     * @throws InvalidUploadState           session expired (AST-DC-08) or not in a completable state
     * @throws UploadTransitionConflict     the session moved/vanished concurrently (AST-DC-08 CAS)
     * @throws AssetRejected                transport gate failed (missing object/size/checksum)
     *
     * @return AssetUploadSession stored session in `uploaded`
     */
    public function handle(
        ActorContext $actor,
        int $sessionId,
        ?string $receivedBytesPath = null,
    ): AssetUploadSession {
        Authorizer::forActor($actor)->requirePermission(Permissions::ASSETS_UPLOAD);

        $session = $this->sessions->findByIdForOwner($sessionId, (int) $actor->userId)
            ?? throw AssetNotFound::forUploadSession($sessionId);

        // ---- AST-DC-08: the TTL window is CLOSED — refuse up front. -------
        // Expired pre-completion rows are purge material; a refusal never
        // mutates them. The buyer/creator starts a NEW session.
        $now = $this->clock->nowString();

        if ($session->expiresAt !== '' && $session->expiresAt < $now) {
            throw InvalidUploadState::sessionExpired($session->expiresAt, $now);
        }

        // ---- initiated -> uploading (bytes incoming; retry-tolerant) ------
        if ($session->status !== UploadStatus::UPLOADING) {
            $this->assertTransition($session, UploadStatus::UPLOADING);

            $uploading = $session->withStatus(UploadStatus::UPLOADING);

            if (! $this->sessions->updateWhenStatus((int) $session->id, $session->status, $uploading)) {
                throw $this->sessionConflict((int) $session->id, $session->status);
            }

            $session = $uploading;
        }

        // ---- Byte delivery: PROXIED (PHP temp file) or DIRECT (S3-M02) ----
        if ($receivedBytesPath !== null) {
            // PROXIED: read the upload temp file and stage the bytes.
            $bytes = @file_get_contents($receivedBytesPath);

            if ($bytes === false || $bytes === '') {
                return $this->failTransport($session, ['received bytes could not be read']);
            }

            try {
                $this->storage->put($session->stagingKey->value, $bytes, 'application/octet-stream');
            } catch (\Throwable $exception) {
                return $this->failTransport($session, ['staging write failed: ' . $exception->getMessage()]);
            }
        } else {
            // DIRECT: the browser already PUT the bytes at the staging key
            // through the presigned capability — verify the STORED object
            // without proxying the binary through application memory.
            if (! $this->storage->exists($session->stagingKey->value)) {
                return $this->failTransport($session, ['the staged object is missing — the direct upload did not land']);
            }

            // Size gate BEFORE the byte read (AST-DC-06, the sizeBytes HEAD
            // seam): a mismatched/huge object is rejected without loading a
            // single byte into memory.
            $stagedSize = $this->storage->sizeBytes($session->stagingKey->value);

            if ($stagedSize !== null) {
                $violations = [];

                if ($stagedSize > AssetRules::MAX_UPLOAD_BYTES) {
                    $violations[] = sprintf('staged size %d bytes exceeds the %d bytes ceiling', $stagedSize, AssetRules::MAX_UPLOAD_BYTES);
                }

                if ($session->declaredSizeBytes !== null && $session->declaredSizeBytes !== $stagedSize) {
                    $violations[] = sprintf(
                        'declared size %d bytes does not match the staged %d bytes',
                        $session->declaredSizeBytes,
                        $stagedSize,
                    );
                }

                if ($violations !== []) {
                    return $this->failTransport($session, $violations);
                }
            }

        }

        // ---- Transport gate: size + checksum (STR-004) ---------------------
        // S3-M03 (AST-S3-05): the DIRECT lane measures from the bounded
        // LOCAL FILE (the streaming materialization — filesize/hash_file,
        // never a whole-body get()); the PROXIED lane keeps the in-memory
        // bytes it already legitimately holds (the multipart upload).
        $transport = $receivedBytesPath !== null
            ? $this->validator->checkTransport(new ValidationInput(
                bytes: $bytes,
                declaredSizeBytes: $session->declaredSizeBytes,
                declaredChecksum: $session->declaredChecksum,
                declaredContentType: null,
                extension: $session->stagingKey->extension(),
            ))
            : $this->transportGateFromFile($session);

        if (! $transport->passed) {
            // PRD fail path: uploading -> failed (recorded, never publishable).
            return $this->failTransport($session, $transport->violations);
        }

        // ---- S3-M02 SEAL: the verified DIRECT bytes become immutable -------
        // The version row will anchor THIS key — a NEW server-minted
        // quarantine key, never the mutable staging key a still-live
        // presigned URL points at (AST-S3-04). The copy runs BEFORE the
        // transaction: a version row must never point at bytes that do not
        // exist; a rolled-back transaction leaves the staging object in
        // place (retry material) and only an unreferenced sealed orphan
        // (the S3-M09 reconciliation input).
        //
        // PROXIED path: NO seal — the staging key is server-internal in the
        // proxied flow (no presigned URL ever pointed at it, so the reuse
        // hazard does not exist) and the version keeps anchoring the
        // staging key exactly as the frozen contract describes. Sealing is
        // strictly the DIRECT-flow mitigation (AST-S3-04).
        $sealedKey = $receivedBytesPath === null
            ? ObjectKey::forStaging(OpaqueId::generate(), $session->stagingKey->extension())
            : null;

        if ($sealedKey !== null) {
            try {
                $this->storage->copy($session->stagingKey->value, $sealedKey->value);
            } catch (\Throwable $exception) {
                return $this->failTransport($session, ['sealing copy failed: ' . $exception->getMessage()]);
            }
        }

        // ---- uploading -> uploaded (version row created) ------------------
        $this->assertTransition($session, UploadStatus::UPLOADED);

        // PM-RIDER-02 (PM3-CAT-08): the effects run inside the
        // AtomicTransaction kernel — a silently failed statement can never
        // commit through the bare primitive. The raced CAS still refuses
        // loudly (the kernel rolls the boundary back and rethrows the
        // typed sessionConflict); the session deliberately STAYS in
        // `uploading`: pre-completion sessions are retry/purge material
        // (STR-005 cleanup seam), and the machine owns no other fail edge
        // from this state. The sealed copy is an unreferenced orphan on a
        // roll back (no version row) — S3-M09 reconciliation material; the
        // STAGING object stays in place for the retry.
        $session = AtomicTransaction::run(
            'asset_upload_sessions#' . $session->id . ':complete',
            function () use ($session, $sealedKey, $actor) {
                $asset = $this->resolveAsset($session);

                $version = $this->versions->insert(AssetVersion::uploaded(
                    assetId: (int) $asset->id,
                    versionNo: $this->versions->nextVersionNumberFor((int) $asset->id),
                    stagingKey: $sealedKey ?? $session->stagingKey,
                    uploadedBy: (int) $actor->userId,
                    storageBucket: $this->storage->bucketName(),
                ));

                // AST-DC-08 CAS: the session row must STILL be in `uploading` at
                // commit time — a purge that deleted the row mid-complete (or a
                // concurrent completion) makes this refuse loudly, rolling the
                // version insert back instead of committing an anchor-less row.
                $uploaded = $session
                    ->withProduced(assetId: (int) $asset->id, versionId: (int) $version->id)
                    ->withStatus(UploadStatus::UPLOADED);

                if (! $this->sessions->updateWhenStatus((int) $session->id, UploadStatus::UPLOADING, $uploaded)) {
                    throw $this->sessionConflict((int) $session->id, UploadStatus::UPLOADING);
                }

                // Outbox event + audit share the completion transaction (invariant 15).
                $this->outbox->append(new AssetUploaded(
                    (int) $asset->id,
                    (int) $version->id,
                    $uploaded->productId,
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

                return $uploaded;
            },
        );

        // ---- S3-M02 post-commit staging cleanup (DIRECT mode only) ----------
        // The version row now anchors the SEALED key; the staging object lost
        // its anchor with the commit (this ordering is deliberate — the
        // AST-S3-07 row-first-purge lesson: never delete the bytes' only
        // anchor before the durable record exists). A failed delete leaves
        // a staging orphan the S3-M09 reconciliation must sweep. The PROXIED
        // path keeps the classic lifecycle (the promotion owns the staging
        // copy, AST-DC-03).
        if ($sealedKey !== null) {
            try {
                $this->storage->delete($session->stagingKey->value);
            } catch (\Throwable $failure) {
                log_message('error', sprintf(
                    '[assets] session %d sealed to "%s" but the staging object "%s" could not be deleted: %s (orphan — S3-M09 reconciliation input)',
                    (int) $session->id,
                    $sealedKey->value,
                    $session->stagingKey->value,
                    $failure->getMessage(),
                ));

                // S3-M09 (AST-S3-07): the failed staging delete becomes
                // DURABLE retry work — the log line is no longer the only
                // record. The sealed master outcome stands (the capture
                // never endangers it; a ledger failure degrades to the log
                // line, never to a rethrow).
                try {
                    $this->cleanupJobs?->enqueueIfAbsent('object-delete', $session->stagingKey->value, $failure->getMessage());
                } catch (\Throwable) {
                    // The ledger itself is unavailable: the log line above
                    // is the last-resort record.
                }
            }
        }

        return $session;
    }

    /**
     * The DIRECT lane's transport gate (S3-M03, AST-S3-05): measured from
     * the bounded LOCAL materialization — the sizeBytes HEAD gate above
     * has already refused oversized/mismatched objects, so this lane
     * supplies the measured checksum (hash_file streams internally —
     * never a whole-body string read of the staged object; the baseline
     * did storage->get() here). Released in the finally (AST-DC-04).
     */
    private function transportGateFromFile(AssetUploadSession $session): ValidationResult
    {
        $stagingPath = $this->storage->localReadablePath($session->stagingKey->value);

        try {
            return $this->validator->checkTransportFile(new FileValidationInput(
                localPath: $stagingPath,
                declaredSizeBytes: $session->declaredSizeBytes,
                declaredChecksum: $session->declaredChecksum,
                declaredContentType: null,
                extension: $session->stagingKey->extension(),
            ));
        } finally {
            $this->storage->releaseLocalPath($stagingPath);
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
     * The write is CAS-fenced (AST-DC-08): a vanished/moved row refuses
     * loudly instead of silently writing nothing.
     *
     * @param list<string> $violations
     */
    private function failTransport(AssetUploadSession $session, array $violations): AssetUploadSession
    {
        $this->assertTransition($session, UploadStatus::FAILED);

        $failed = $session->withStatus(UploadStatus::FAILED, implode('; ', $violations));

        if (! $this->sessions->updateWhenStatus((int) $session->id, $session->status, $failed)) {
            throw $this->sessionConflict((int) $session->id, $session->status);
        }

        $this->audit->record(
            'asset.upload_failed',
            'asset_upload_session',
            $session->id,
            ['violations' => $violations, 'user_id' => $session->userId],
        );

        throw AssetRejected::atTransport($violations);
    }

    /** Distinguish vanished vs concurrently-moved for the conflict message. */
    private function sessionConflict(int $sessionId, UploadStatus $expected): UploadTransitionConflict
    {
        $current = $this->sessions->findById($sessionId);

        return $current === null
            ? UploadTransitionConflict::sessionRowVanished($sessionId)
            : UploadTransitionConflict::sessionRowMoved($sessionId, $expected->value, $current->status->value);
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
