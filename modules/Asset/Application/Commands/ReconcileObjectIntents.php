<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Time\Clock;
use Modules\Asset\Config\AssetRules;
use Modules\Asset\Domain\Contracts\AssetCleanupJobRepositoryInterface;
use Modules\Asset\Domain\Contracts\AssetPreviewDerivativeRepositoryInterface;
use Modules\Asset\Domain\Contracts\AssetVersionRepositoryInterface;
use Modules\Asset\Domain\Contracts\ObjectIntentRepositoryInterface;
use Modules\Asset\Domain\Entities\ObjectIntent;
use Modules\Asset\Domain\Enums\CleanupJobStatus;
use Modules\Asset\Domain\Enums\PreviewDerivativeStatus;

/**
 * S3-M12 (the re-audit work order §5): the COMPLETE orphan
 * reconciliation over the durable object-intent ledger.
 *
 * Phase 1 (the closure sweep): cleanup_pending intents whose scheduled
 * object-delete job has closed (done/dead) — the intent ledger's own
 * closure, audited.
 *
 * Phase 2 (the orphan candidates): pending intents older than the grace
 * horizon. For each: the reference re-check NOW (a version row carrying
 * the key, or a generated derivative row — the single reference oracle,
 * composed from the existing repository seams): referenced -> the
 * delete is CANCELLED and the row moves to referenced (audited);
 * unreferenced -> the M09 durable cleanup ledger enqueue + the row moves
 * to cleanup_pending (audited).
 *
 * Invariants: idempotent (the state machine never re-selects a
 * processed row; the M09 (kind, key) unique makes duplicate enqueues
 * safe); bounded (the limit applies to BOTH phases); grace-honoring
 * (fresh in-flight intents untouched); FAIL-CLOSED (a ledger-scan
 * failure propagates — zero deletes scheduled on a failed inventory);
 * the inventory strategy is the durable intent ledger (the documented
 * §5.4 choice — no provider listing surface was added).
 *
 * @covers S3-M12
 */
final class ReconcileObjectIntents
{
    public function __construct(
        private readonly ObjectIntentRepositoryInterface $intents,
        private readonly AssetCleanupJobRepositoryInterface $jobs,
        private readonly AssetVersionRepositoryInterface $versions,
        private readonly AssetPreviewDerivativeRepositoryInterface $derivatives,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
        private readonly int $graceSeconds = AssetRules::OBJECT_INTENT_GRACE_SECONDS,
    ) {
    }

    /**
     * @param int $limit bounded batch per phase per run
     *
     * @return array{swept: int, checked: int, referenced: int, scheduled: int}
     */
    public function reconcile(int $limit): array
    {
        $summary = ['swept' => 0, 'checked' => 0, 'referenced' => 0, 'scheduled' => 0];

        // ---- Phase 1: the closure sweep --------------------------------
        foreach ($this->intents->findCleanupPending($limit) as $intent) {
            $job = $this->jobs->findFor('object-delete', $intent->objectKey);

            if ($job === null) {
                // No scheduled job (e.g. the rollback already deleted the
                // object best-effort): leave the row for the next sweep —
                // the reconciler never invents destructive work.
                continue;
            }

            if ($job->status === CleanupJobStatus::DONE) {
                $this->intents->save($intent->asDone($this->clock->nowString()));
                $summary['swept']++;

                $this->auditIntent($intent, 'asset.object_intent_done', 'the scheduled cleanup closed');
            } elseif ($job->status === CleanupJobStatus::DEAD) {
                $this->intents->save($intent->asDead($this->clock->nowString()));
                $summary['swept']++;

                $this->auditIntent($intent, 'asset.object_intent_dead', 'the scheduled cleanup terminated dead');
            }
        }

        // ---- Phase 2: the orphan candidates ------------------------------
        // The grace horizon: only intents recorded strictly before now -
        // grace are candidates (in-flight copy/transaction windows and
        // their retries are protected; fresh references have time to land).
        $horizon = $this->clock->now()
            ->modify(sprintf('-%d seconds', $this->graceSeconds))
            ->format('Y-m-d H:i:s');

        foreach ($this->intents->findPendingBeyond($horizon, $limit) as $intent) {
            $summary['checked']++;

            // The reference re-check — RIGHT HERE, before any delete is
            // scheduled: a referenced object is never cleanup material.
            if ($this->objectIsReferenced($intent->objectKey)) {
                $this->intents->save($intent->asReferenced($this->clock->nowString()));
                $summary['referenced']++;

                $this->auditIntent($intent, 'asset.object_intent_referenced', 'the reference exists — the delete is cancelled');

                continue;
            }

            // The durable cleanup enqueue (the M09 ledger owns the retry
            // machinery: bounded backoff, the terminal dead state).
            $this->jobs->enqueueIfAbsent(
                'object-delete',
                $intent->objectKey,
                'orphan reconciliation: unreferenced beyond grace (' . $intent->intentKind . ')',
            );

            $this->intents->save($intent->asCleanupPending($this->clock->nowString()));
            $summary['scheduled']++;

            $this->auditIntent($intent, 'asset.orphan_scheduled', 'unreferenced beyond grace — scheduled through the durable cleanup ledger');
        }

        return $summary;
    }

    /**
     * The single reference oracle: a committed asset_versions row carrying
     * the key (the ready master's anchor), or a generated preview
     * derivative row (the derived surface's anchor).
     */
    private function objectIsReferenced(string $objectKey): bool
    {
        if ($this->versions->objectKeyExists($objectKey)) {
            return true;
        }

        $derivative = $this->derivatives->findByObjectKey($objectKey);

        return $derivative !== null && $derivative->status === PreviewDerivativeStatus::GENERATED;
    }

    /** The reconcile decision row — object_key + intent kind only, never a credential or signed URL. */
    private function auditIntent(ObjectIntent $intent, string $action, string $note): void
    {
        $this->audit->record(
            $action,
            'asset_object_intent',
            $intent->id,
            [
                'intent_kind' => $intent->intentKind,
                'object_key'  => $intent->objectKey,
                'note'        => $note,
                'checked_at'  => $this->clock->nowString(),
            ],
        );
    }
}
