<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Time\Clock;
use Modules\Asset\Domain\Contracts\AssetCleanupJobRepositoryInterface;
use Modules\Asset\Domain\Contracts\AssetUploadSessionRepositoryInterface;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;

/**
 * Purge expired pre-completion upload sessions WITH their staged bytes
 * (AST-DC-01 — the Asset–S3 Distributed Consistency audit, batch B).
 *
 * The seam previously existed (`purgeExpired()`) but had ZERO callers and
 * deleted rows WITHOUT the staging objects they anchored — a session in
 * `uploading` can already carry staged bytes (CompleteUploadSession::put
 * runs before any version row exists), so every purge leaked the bytes
 * forever. This use case is the cleanup job's engine:
 *
 *   1. candidates  — rows in `initiated`/`uploading` past their TTL
 *                    (findExpiredPreCompletion; post-completion rows are
 *                    machine history and NEVER purge);
 *   2. row delete  — CONDITIONAL per row (deleteOneIfStillExpired): a
 *                    session that completed between the select and the
 *                    delete survives — the complete-vs-purge race resolves
 *                    at the WHERE clause, not in application code;
 *   3. bytes       — for each actually-deleted row, best-effort delete of
 *                    the staging object (its only DB anchor is gone);
 *                    failure is logged + counted, never thrown — the DB
 *                    purge stands and the next sweep retries the bytes;
 *   4. audit       — one `asset.upload_session_purged` row per purged
 *                    session (actor-less sweep context; the operator's
 *                    evidence that the TTL contract is enforced).
 *
 * Scheduled surface: `php spark asset:purge-sessions` (hourly per
 * Config\Tasks + the SCHEDULER runbook) — STR-005's "incomplete uploads
 * are cleaned by the lifecycle job" requirement.
 *
 * @covers STR-005 STR-002
 */
final class PurgeExpiredUploadSessions
{
    public function __construct(
        private readonly AssetUploadSessionRepositoryInterface $sessions,
        private readonly StorageAdapterInterface $storage,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
        private readonly ?AssetCleanupJobRepositoryInterface $cleanupJobs = null,
    ) {
    }

    /**
     * One purge sweep.
     *
     * @return array{purged: int, objects_deleted: int, objects_failed: int, candidates: int}
     */
    public function purge(): array
    {
        $cutoff     = $this->clock->nowString();
        $candidates = $this->sessions->findExpiredPreCompletion($cutoff);

        $purged = 0;
        $objectsDeleted = 0;
        $objectsFailed  = 0;

        foreach ($candidates as $session) {
            // Conditional delete: the complete-vs-purge race resolves here.
            if (! $this->sessions->deleteOneIfStillExpired((int) $session->id, $cutoff)) {
                continue; // Completed (or already purged) between select and delete.
            }

            $purged++;

            // The staged bytes lost their only DB anchor with the row.
            try {
                $this->storage->delete($session->stagingKey->value);
                $objectsDeleted++;
            } catch (\Throwable $failure) {
                $objectsFailed++;

                log_message('error', sprintf(
                    '[asset:purge-sessions] row %d purged but staging object "%s" could not be deleted: %s',
                    (int) $session->id,
                    $session->stagingKey->value,
                    $failure->getMessage(),
                ));

                // S3-M09 (AST-S3-07): the purge row is gone — the staging
                // bytes' only DB anchor with it. The failed delete becomes
                // DURABLE retry work (the ledger survives the row that
                // motivated it); a ledger failure degrades to the log line.
                try {
                    $this->cleanupJobs?->enqueueIfAbsent('object-delete', $session->stagingKey->value, $failure->getMessage());
                } catch (\Throwable) {
                    // The ledger itself is unavailable.
                }
            }

            $this->audit->record(
                'asset.upload_session_purged',
                'asset_upload_session',
                $session->id,
                [
                    'staging_key' => $session->stagingKey->value,
                    'status'      => $session->status->value,
                    'expires_at'  => $session->expiresAt,
                    'swept_at'    => $cutoff,
                    'actor'       => 'asset-purge-worker',
                ],
            );
        }

        return [
            'candidates'      => count($candidates),
            'purged'          => $purged,
            'objects_deleted' => $objectsDeleted,
            'objects_failed'  => $objectsFailed,
        ];
    }
}
