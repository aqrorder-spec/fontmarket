<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Time\Clock;
use Modules\Asset\Config\AssetRules;
use Modules\Asset\Domain\Contracts\AssetCleanupJobRepositoryInterface;
use Modules\Asset\Domain\Contracts\AssetPreviewDerivativeRepositoryInterface;
use Modules\Asset\Domain\Contracts\AssetVersionRepositoryInterface;
use Modules\Asset\Domain\Entities\AssetCleanupJob;
use Modules\Asset\Domain\Enums\PreviewDerivativeStatus;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;
use Throwable;

/**
 * S3-M09 (work order §5; AST-S3-07): the durable cleanup processor —
 * every due job retries its delete with BOUNDED EXPONENTIAL BACKOFF
 * (2^n hours, capped at 24h); after CLEANUP_MAX_ATTEMPTS failures the
 * row terminates DEAD (the dead-letter state, audited for the
 * operator). Idempotent: done/dead rows are never selected again, and
 * the (kind, key) unique key makes duplicate enqueues safe.
 *
 * S3-M15 (§8.2): every candidate is claimed through the ATOMIC lease
 * CAS before any processing — two workers can never process the same
 * row destructively (the loser skips with the contended summary), and
 * a crashed worker's lease recovers through the same CAS.
 *
 * The processor NEVER deletes a referenced ready object: it only
 * processes keys that a capture point (a failed best-effort delete)
 * already decided were garbage.
 *
 * @covers S3-M09 (AST-S3-07)
 */
final class ProcessCleanupJobs
{
    public function __construct(
        private readonly AssetCleanupJobRepositoryInterface $jobs,
        private readonly StorageAdapterInterface $storage,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
        private readonly ?AssetVersionRepositoryInterface $versions = null,
        private readonly ?AssetPreviewDerivativeRepositoryInterface $derivatives = null,
    ) {
    }

    /**
     * @param int $limit bounded batch per run
     *
     * @return array{processed: int, done: int, failed: int, dead: int, skipped: int, contended: int}
     */
    public function process(int $limit): array
    {
        $summary = ['processed' => 0, 'done' => 0, 'failed' => 0, 'dead' => 0, 'skipped' => 0, 'contended' => 0];

        foreach ($this->jobs->findDueBatch($limit) as $candidate) {
            // S3-M15 (the work order §8.2's concurrency fix): the ATOMIC
            // lease claim — a lost race (null) means another worker holds
            // the row: skip it, never process it (no double delete, no
            // double close). A won claim rides the existing machine.
            $job = $this->jobs->claim((int) $candidate->id);

            if ($job === null) {
                $summary['contended']++;

                continue;
            }

            $summary['processed']++;

            // S3-M12: the pre-delete reference re-check (the work order
            // §5.3's last bullet): a due delete whose object has BECOME
            // referenced (the reconciler -> processor race window) is
            // REFUSED — the row closes with the operator-visible skip
            // note, never a destructive delete. The optional seams keep
            // every existing wiring (and every existing test) unchanged.
            if ($this->objectIsReferenced($job->objectKey)) {
                $this->jobs->save($job->asSkippedReferenced($this->clock->nowString()));
                $summary['skipped']++;

                $this->audit->record(
                    'asset.cleanup_referenced_skip',
                    'asset_cleanup_job',
                    $job->id,
                    ['object_key' => $job->objectKey, 'note' => 'the object became referenced — the delete is refused'],
                );

                continue;
            }

            try {
                $this->storage->delete($job->objectKey);

                $this->jobs->save($job->asDone($this->clock->nowString()));
                $summary['done']++;

                $this->audit->record(
                    'asset.cleanup_done',
                    'asset_cleanup_job',
                    $job->id,
                    ['object_key' => $job->objectKey, 'attempts' => $job->attempts],
                );
            } catch (Throwable $failure) {
                $attempts = $job->attempts + 1;
                // Redacted BEFORE persisting: no URL-shaped value (query
                // strings, signatures) can ride the ledger (plan
                // invariant 4 / AST-DC-07).
                $error = AssetCleanupJob::redactError($failure->getMessage());

                if ($attempts >= AssetRules::CLEANUP_MAX_ATTEMPTS) {
                    $this->jobs->save($job->asDead($attempts, $error, $this->clock->nowString()));
                    $summary['dead']++;

                    $this->audit->record(
                        'asset.cleanup_dead',
                        'asset_cleanup_job',
                        $job->id,
                        ['object_key' => $job->objectKey, 'attempts' => $attempts],
                    );
                } else {
                    $backoffSeconds = min(2 ** $attempts * 3600, AssetRules::CLEANUP_BACKOFF_CAP_SECONDS);
                    $nextAttemptAt  = $this->clock->now()
                        ->modify(sprintf('+%d seconds', $backoffSeconds))
                        ->format('Y-m-d H:i:s');

                    $this->jobs->save($job->asRetry($attempts, $error, $nextAttemptAt, $this->clock->nowString()));
                    $summary['failed']++;
                }
            }
        }

        return $summary;
    }

    /**
     * S3-M12: the reference oracle (the SAME composition the reconciler
     * uses): a committed asset_versions row carrying the key, or a
     * generated derivative row. Null seams (the legacy wiring) keep the
     * exact pre-S3-M12 behavior — no re-check, every due delete processed.
     */
    private function objectIsReferenced(string $objectKey): bool
    {
        if ($this->versions !== null && $this->versions->objectKeyExists($objectKey)) {
            return true;
        }

        if ($this->derivatives !== null) {
            $derivative = $this->derivatives->findByObjectKey($objectKey);

            if ($derivative !== null && $derivative->status === PreviewDerivativeStatus::GENERATED) {
                return true;
            }
        }

        return false;
    }
}
