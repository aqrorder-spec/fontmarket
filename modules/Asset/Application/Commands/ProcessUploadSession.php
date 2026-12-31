<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\Authorizer;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\Tx\AtomicTransaction;
use Common\Identity\OpaqueId;
use Common\State\TransitionGuard;
use Common\Time\Clock;
use Modules\Asset\Config\AssetRules;
use Modules\Asset\Domain\Contracts\AssetRepositoryInterface;
use Modules\Asset\Domain\Contracts\AssetScanResultRepositoryInterface;
use Modules\Asset\Domain\Contracts\AssetScannerInterface;
use Modules\Asset\Domain\Contracts\AssetCleanupJobRepositoryInterface;
use Modules\Asset\Domain\Contracts\AssetUploadSessionRepositoryInterface;
use Modules\Asset\Domain\Contracts\AssetValidatorInterface;
use Modules\Asset\Domain\Contracts\AssetVersionRepositoryInterface;
use Modules\Asset\Domain\Contracts\ObjectIntentRepositoryInterface;
use Modules\Asset\Domain\Entities\AssetUploadSession;
use Modules\Asset\Domain\Entities\AssetVersion;
use Modules\Asset\Domain\Entities\AssetScanResult;
use Modules\Asset\Domain\Enums\UploadStatus;
use Modules\Asset\Domain\Events\AssetValidationPassed;
use Modules\Asset\Domain\Exceptions\AssetNotFound;
use Modules\Asset\Domain\Exceptions\AssetRejected;
use Modules\Asset\Domain\Exceptions\InvalidUploadState;
use Modules\Asset\Domain\Exceptions\UploadTransitionConflict;
use Modules\Asset\Domain\State\UploadTransitions;
use Modules\Asset\Domain\ValueObjects\FileValidationInput;
use Modules\Asset\Domain\ValueObjects\ObjectKey;
use Modules\Asset\Domain\ValueObjects\ScanSubject;
use Modules\Asset\Domain\ValueObjects\ValidationResult;
use Modules\Asset\Infrastructure\Adapters\Storage\CopyObjectOptions;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;

/**
 * Drive the inspection tail of the upload lifecycle (STR-006/STR-007;
 * PRD §6.8 machine: uploaded -> quarantined -> scanning -> validated -> ready
 * with fail paths scanning -> rejected and validated -> rejected).
 *
 * The command advances ONE session as far as the gates allow and records
 * every stage transition — that is what makes "asset never `ready` before
 * scan completes" auditable (STR-006): the ready transition is only written
 * AFTER a passed asset_scan_results row exists.
 *
 * Atomicity + fencing (AST-DC-02): every machine stage advances BOTH rows
 * (session + mirrored version) inside ONE transaction through
 * compare-and-set repository writes — a crash between the two writes can no
 * longer wedge the machine (the old non-atomic pair could leave
 * session=quarantined/version=uploaded and a re-run would fail the invalid
 * version edge forever), and two concurrent `asset:process-queue` workers
 * can no longer double-insert scan rows or double-promote: the second
 * worker loses the CAS and surfaces a typed UploadTransitionConflict.
 *
 * Ordering note (storage vs DB): the promotion COPY of bytes to the final
 * key happens BEFORE the ready-status transaction. If the DB write then
 * fails, the orphaned final object is left for cleanup while the DB never
 * lies about readiness — the version stays `validated` (retryable; a
 * retry mints a fresh final key, keeping STR-007's no-overwrite property).
 *
 * Delivery note: the MVP controller invokes this synchronously after
 * completion; owner deployments with a real AV should run it from a queue
 * worker instead (NEEDS_REVIEW — the seam stays identical either way).
 *
 * @covers STR-002 STR-004 STR-006 STR-007
 */
final class ProcessUploadSession
{
    public function __construct(
        private readonly AssetUploadSessionRepositoryInterface $sessions,
        private readonly AssetVersionRepositoryInterface $versions,
        private readonly AssetRepositoryInterface $assets,
        private readonly AssetScanResultRepositoryInterface $scans,
        private readonly AssetScannerInterface $scanner,
        private readonly AssetValidatorInterface $validator,
        private readonly StorageAdapterInterface $storage,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
        private readonly ?AssetCleanupJobRepositoryInterface $cleanupJobs = null,
        private readonly ?ObjectIntentRepositoryInterface $objectIntents = null,
    ) {
    }

    /**
     * Resumable: a run interrupted at any recorded stage is re-runnable —
     * the command walks the REMAINING machine stages only (queue-worker
     * friendly for owner deployments with a real AV; see class docblock).
     *
     * @throws AuthorizationDeniedException  actor lacks assets.upload / IDOR
     * @throws AssetNotFound                  session/version does not exist
     * @throws InvalidUploadState             session terminal/not processable, or expired
     * @throws UploadTransitionConflict       a concurrent worker advanced the rows
     * @throws AssetRejected                  terminal rejection (scan/content)
     *
     * @return AssetUploadSession stored session at its reached state
     */
    public function handle(ActorContext $actor, int $sessionId): AssetUploadSession
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::ASSETS_UPLOAD);

        $session = $this->sessions->findByIdForOwner($sessionId, (int) $actor->userId)
            ?? throw AssetNotFound::forUploadSession($sessionId);

        // Idempotent tail: already promoted.
        if ($session->status === UploadStatus::READY) {
            return $session;
        }

        if ($session->status->isTerminal()) {
            throw InvalidUploadState::fromTransitionFailure(
                new \Common\State\InvalidTransitionException(
                    $session->status->value,
                    'ready',
                    'asset upload session',
                    'session is terminal (failed/rejected) — start a new upload',
                ),
            );
        }

        $version = $this->versions->findById((int) $session->versionId)
            ?? throw AssetNotFound::forVersion((int) $session->versionId);

        // ---- uploaded -> quarantined (seal the quarantine window) ----------
        if ($session->status === UploadStatus::UPLOADED) {
            [$session, $version] = $this->advancePair($session, $version, UploadStatus::QUARANTINED);
        }

        // ---- quarantined -> scanning (inspection stage begins) ------------
        if ($session->status === UploadStatus::QUARANTINED) {
            [$session, $version] = $this->advancePair($session, $version, UploadStatus::SCANNING);
        }

        // ---- STR-006: run the scanner seam and RECORD the outcome -----------
        // S3-M03 (AST-S3-05/06): ONE bounded materialization serves the
        // scanner AND the validated-stage content gate — the old tail
        // materialized for the scanner and then re-read the WHOLE object
        // as a string for the content gate. The streaming seam below
        // (localReadablePath/readToStream) never builds that string;
        // releaseLocalPath in the finally covers success, the rejection
        // throws, AND any crash-abort path.
        $content = null;

        if ($session->status === UploadStatus::SCANNING) {
            $stagingPath = $this->storage->localReadablePath($version->objectKey->value);

            try {
                $outcome = $this->scanner->scan(new ScanSubject(
                    stagingPath: $stagingPath,
                    objectKey: $version->objectKey->value,
                    checksumSha256: $version->checksumSha256,
                    sizeBytes: $version->sizeBytes,
                    contentType: $version->contentType,
                ));

                $this->scans->insert(AssetScanResult::record(
                    assetVersionId: (int) $version->id,
                    scanner: $outcome->scanner,
                    verdict: $outcome->verdict,
                    findings: $outcome->findings,
                    scannedAt: $this->clock->nowString(),
                ));

                if (! $outcome->passed()) {
                    // PRD fail path: scanning -> rejected.
                    $this->reject($session, $version, $outcome->findings);

                    throw AssetRejected::atScan($outcome->findings);
                }

                // scanning -> validated (inspection passed; facts recorded).
                [$session, $version] = $this->advancePair($session, $version, UploadStatus::VALIDATED);

                // ---- STR-004 validated stage: integrity/metadata gate ------
                // On the SAME bounded local file (the streaming lane).
                $content = $this->gateContent($session, $version, $stagingPath);
            } finally {
                // AST-DC-04: adapters that MATERIALIZED a temp copy (S3) delete
                // it here; local adapters no-op (the path is the live object).
                // The old leak: every S3-hosted scan dropped a full-size
                // /tmp/fm-s3-* file that nothing ever removed.
                $this->storage->releaseLocalPath($stagingPath);
            }
        } elseif ($session->status === UploadStatus::VALIDATED) {
            // Resumable tail: a worker that advanced the rows to validated
            // but died before promotion re-enters here — the content gate
            // materializes the bounded file ONCE for its own needs.
            $stagingPath = $this->storage->localReadablePath($version->objectKey->value);

            try {
                $content = $this->gateContent($session, $version, $stagingPath);
            } finally {
                $this->storage->releaseLocalPath($stagingPath);
            }
        }

        if ($content === null) {
            // Unreachable by the machine invariants (every entry state is
            // terminal-refused, ready-returned, or gated above); kept as an
            // explicit fail-closed guard, never a silent null promotion.
            throw new \RuntimeException('The validated-stage content gate must have run before promotion.');
        }

        // ---- validated -> ready: promote to the FINAL immutable key --------
        return $this->promote($session, $version, $content, $actor->correlationId);
    }

    /**
     * STR-004 validated-stage gate over the BOUNDED local file (S3-M03):
     * the streaming lane (filesize/hash_file/bounded probe — never a
     * whole-body string). The fail path and its wordings are IDENTICAL
     * to the frozen bytes lane (validated -> rejected, never publishable).
     */
    private function gateContent(
        AssetUploadSession $session,
        AssetVersion $version,
        string $stagingPath,
    ): ValidationResult {
        $content = $this->validator->validateContentFile(new FileValidationInput(
            localPath: $stagingPath,
            declaredSizeBytes: $session->declaredSizeBytes,
            declaredChecksum: $session->declaredChecksum,
            declaredContentType: null,
            extension: $version->objectKey->extension(),
        ));

        if (! $content->passed) {
            // PRD fail path: validated -> rejected (integrity/metadata check failed).
            $this->reject($session, $version, implode('; ', $content->violations));

            throw AssetRejected::atContentValidation($content->violations);
        }

        return $content;
    }

    /**
     * Promotion (STR-002/STR-007): mint a fresh server-generated FINAL key,
     * copy the bytes out of quarantine into it, then commit the ready
     * transition + event + audit in one DB transaction.
     *
     * The ready writes are CAS-fenced (AST-DC-02): a concurrent worker that
     * already promoted this version loses NOTHING here — its stale writes
     * refuse, and a typed UploadTransitionConflict rolls the whole
     * promotion transaction back (no second final key, no overwritten
     * promotion, STR-007 intact).
     */
    private function promote(
        AssetUploadSession $session,
        AssetVersion $version,
        ValidationResult $content,
        string $correlationId,
    ): AssetUploadSession {
        $asset = $this->assets->findById((int) $version->assetId)
            ?? throw AssetNotFound::forAsset((int) $version->assetId);

        $finalKey = ObjectKey::forFinal(
            $asset->assetClass,
            OpaqueId::generate(),
            $content->extension ?? $version->objectKey->extension(),
        );

        // S3-M04 (AST-S3-02): ONE variable feeds BOTH the object metadata
        // and the ready row — the final object's stamped content type and
        // the authoritative DB row's content type are the SAME fact by
        // construction (the DB/S3 metadata divergence closed at the seam;
        // the staging octet-stream never survives promotion).
        $contentType = $content->contentType ?? 'application/octet-stream';

        // Storage first (see ordering note in the class docblock): the
        // promotion copy REPLACES the staging metadata with the validated
        // facts plus the fail-closed delivery posture (attachment until an
        // approved preview surface exists; conservative private caching —
        // AssetRules::FINAL_OBJECT_* constants, the S3-M06/M07 refinement
        // points).
        //
        // S3-M12 (the orphan-crash-window closure): the durable object
        // INTENT is recorded BEFORE the copy — a crash between the copy
        // and the committed ready transaction leaves the bytes with a
        // DURABLE pending row for the reconciler (grace + reference
        // re-check + the M09 cleanup ledger), never an anonymous orphan.
        // Quiet by construction (the capture-never-endangers-the-master
        // invariant): a ledger failure degrades to the log line.
        $this->recordFinalIntentQuietly($finalKey->value, (int) $version->id);

        $this->storage->copy(
            $version->objectKey->value,
            $finalKey->value,
            CopyObjectOptions::replace(
                contentType: $contentType,
                contentDisposition: AssetRules::FINAL_OBJECT_DISPOSITION,
                cacheControl: AssetRules::FINAL_OBJECT_CACHE_CONTROL,
            ),
        );

        // PM-RIDER-02 (PM3-CAT-08): the effects run inside the
        // AtomicTransaction kernel — a silently failed statement can never
        // commit through the bare primitive. The AST-DC-03(b) catch-extra
        // (the minted-but-unreferenced FINAL key) is preserved by the
        // wrapping catch: the kernel rolls the boundary back and rethrows
        // the ORIGINAL exception, then the orphan delete runs.
        try {
            $session = AtomicTransaction::run(
                'asset_upload_sessions#' . $session->id . ':promote',
                function () use ($version, $finalKey, $contentType, $content, $asset, $session, $correlationId) {
                    // STR-006 machine backing: assert the passed scan row exists
                    // before the ready status is written.
                    if (! $this->scans->hasPassedScan((int) $version->id)) {
                        throw new \RuntimeException(
                            'Refusing promotion: no passed inspection record (STR-006).',
                        );
                    }

                    $promoted = $version->promoteKey(
                        finalKey: $finalKey,
                        contentType: $contentType,
                        checksum: $content->checksumSha256 ?? (string) $version->checksumSha256,
                        sizeBytes: $content->sizeBytes ?? (int) $version->sizeBytes,
                        encryption: null,
                    );

                    if (! $this->versions->updateWhenStatus((int) $version->id, $version->status, $promoted)) {
                        throw $this->versionConflict((int) $version->id, $version->status);
                    }

                    $this->assets->update($asset->withCurrentVersion((int) $version->id));

                    $readySession = $session->withStatus(UploadStatus::READY);

                    if (! $this->sessions->updateWhenStatus((int) $session->id, $session->status, $readySession)) {
                        throw $this->sessionConflict((int) $session->id, $session->status);
                    }

                    // Outbox event + audit share the promotion transaction (invariant 15).
                    $this->outbox->append(new AssetValidationPassed(
                        (int) $version->assetId,
                        (int) $version->id,
                        $readySession->productId,
                    ));

                    $this->audit->record(
                        'asset.validation_passed',
                        'asset_version',
                        $version->id,
                        [
                            'asset_id'        => $version->assetId,
                            'asset_version_id' => $version->id,
                            'user_id'         => $readySession->userId,
                            'correlation_id'  => $correlationId,
                        ],
                    );

                    return $readySession;
                },
            );
        } catch (\Throwable $exception) {
            // AST-DC-03(b): the fresh FINAL key was minted by THIS attempt
            // and is referenced by no committed row — delete it so a failed
            // promotion stops leaking the copy (the DB never claimed ready;
            // a retry mints a fresh key, STR-007 intact).
            $this->deleteQuietly($finalKey->value);

            throw $exception;
        }

        // S3-M12: the ready row now references the final key — the
        // intent row closes as referenced (quiet: a surviving pending
        // row self-heals through the reconciler's re-check).
        $this->markIntentReferencedQuietly($finalKey->value);

        // AST-DC-03(a): the staging object's DB anchor is GONE with the
        // promotion (the committed row carries the FINAL key) — delete
        // the quarantine bytes now so successful uploads stop leaking
        // them forever. Best-effort: the promotion is already durable;
        // a failed delete is logged for the operator, never thrown.
        $this->deleteQuietly($version->objectKey->value);

        return $session;
    }

    /**
     * Terminal rejection writer (scanning/validated -> rejected on the
     * session, mirrored on the version). Recorded — never publishable.
     * Both writes are CAS-fenced (AST-DC-02): a concurrent worker that
     * already moved the rows makes this rejection refuse loudly instead of
     * overwriting the concurrent transition.
     */
    private function reject(AssetUploadSession $session, AssetVersion $version, string $reason): void
    {
        // PM-RIDER-02 (PM3-CAT-08): inside the AtomicTransaction kernel —
        // both CAS-fenced writes and the audit row land together or not at
        // all (a silent statement failure can never commit).
        AtomicTransaction::run(
            'asset_upload_sessions#' . $session->id . ':reject',
            function () use ($session, $version, $reason) {
                $rejectedVersion = $version->withStatus(UploadStatus::REJECTED);

                if (! $this->versions->updateWhenStatus((int) $version->id, $version->status, $rejectedVersion)) {
                    throw $this->versionConflict((int) $version->id, $version->status);
                }

                $rejectedSession = $session->withStatus(UploadStatus::REJECTED, $reason);

                if (! $this->sessions->updateWhenStatus((int) $session->id, $session->status, $rejectedSession)) {
                    throw $this->sessionConflict((int) $session->id, $session->status);
                }

                $this->audit->record(
                    'asset.rejected',
                    'asset_version',
                    $version->id,
                    ['asset_id' => $version->assetId, 'reason' => $reason, 'user_id' => $session->userId],
                );
            },
        );
    }

    /**
     * Atomically advance BOTH machine rows (session + mirrored version) with
     * compare-and-set fencing (AST-DC-02): one transaction, one
     * expected-status guard per row. A crash mid-pair can no longer wedge
     * the machine (both rows move together or neither), and a concurrent
     * worker loses the CAS loudly.
     *
     * @return array{0: AssetUploadSession, 1: AssetVersion}
     */
    private function advancePair(AssetUploadSession $session, AssetVersion $version, UploadStatus $to): array
    {
        try {
            TransitionGuard::assert($session->status, $to, UploadTransitions::MAP, 'asset upload session');
            TransitionGuard::assert($version->status, $to, UploadTransitions::MAP, 'asset version');
        } catch (\Common\State\InvalidTransitionException $exception) {
            throw InvalidUploadState::fromTransitionFailure($exception);
        }

        // PM-RIDER-02 (PM3-CAT-08): inside the AtomicTransaction kernel —
        // both machine rows move together or not at all (a silent
        // statement failure can never commit through the bare primitive).
        return AtomicTransaction::run(
            'asset_upload_sessions#' . $session->id . ':advance',
            function () use ($session, $version, $to): array {
                $nextSession = $session->withStatus($to);

                if (! $this->sessions->updateWhenStatus((int) $session->id, $session->status, $nextSession)) {
                    throw $this->sessionConflict((int) $session->id, $session->status);
                }

                $nextVersion = $version->withStatus($to);

                if (! $this->versions->updateWhenStatus((int) $version->id, $version->status, $nextVersion)) {
                    throw $this->versionConflict((int) $version->id, $version->status);
                }

                return [$nextSession, $nextVersion];
            },
        );
    }

    /**
     * Best-effort orphan cleanup (AST-DC-03): never throws — the caller's
     * durable outcome (committed promotion / typed failure) stands, and a
     * failed byte delete surfaces in the log for the operator instead.
     */
    private function deleteQuietly(string $objectKey): void
    {
        try {
            $this->storage->delete($objectKey);
        } catch (\Throwable $failure) {
            log_message('error', sprintf(
                '[asset] orphaned-object cleanup failed for key "%s": %s',
                $objectKey,
                $failure->getMessage(),
            ));

            // S3-M09 (AST-S3-07): the failed delete becomes DURABLE retry
            // work — no best-effort-only path remains. The promotion's own
            // outcome stands (the capture never endangers the master).
            try {
                $this->cleanupJobs?->enqueueIfAbsent('object-delete', $objectKey, $failure->getMessage());
            } catch (\Throwable) {
                // The ledger itself is unavailable: the log line above is
                // the last-resort record (never a failure of the master path).
            }
        }
    }

    /**
     * S3-M12: record the final-key intent BEFORE the promotion copy (the
     * crash-window capture). Quiet by construction: a ledger failure
     * degrades to the log line — the promotion itself never fails on it.
     */
    private function recordFinalIntentQuietly(string $finalKey, int $versionId): void
    {
        try {
            $this->objectIntents?->record('sealed-final', $finalKey, $versionId);
        } catch (\Throwable $ledgerFailure) {
            log_message('error', sprintf(
                '[asset] object-intent capture failed for the promotion key "%s": %s',
                $finalKey,
                $ledgerFailure->getMessage(),
            ));
        }
    }

    /**
     * S3-M12: close the final-key intent as referenced after the committed
     * ready transaction. Quiet: a surviving pending row self-heals through
     * the reconciler's reference re-check.
     */
    private function markIntentReferencedQuietly(string $finalKey): void
    {
        try {
            $this->objectIntents?->markReferenced('sealed-final', $finalKey);
        } catch (\Throwable $ledgerFailure) {
            log_message('error', sprintf(
                '[asset] object-intent closure failed for the promotion key "%s": %s',
                $finalKey,
                $ledgerFailure->getMessage(),
            ));
        }
    }

    /** Distinguish vanished vs concurrently-moved for the conflict message. */
    private function sessionConflict(int $sessionId, UploadStatus $expected): UploadTransitionConflict
    {
        $current = $this->sessions->findById($sessionId);

        return $current === null
            ? UploadTransitionConflict::sessionRowVanished($sessionId)
            : UploadTransitionConflict::sessionRowMoved($sessionId, $expected->value, $current->status->value);
    }

    /** Distinguish vanished vs concurrently-moved for the conflict message. */
    private function versionConflict(int $versionId, UploadStatus $expected): UploadTransitionConflict
    {
        $current = $this->versions->findById($versionId);

        return $current === null
            ? UploadTransitionConflict::versionRowVanished($versionId)
            : UploadTransitionConflict::versionRowMoved($versionId, $expected->value, $current->status->value);
    }
}
