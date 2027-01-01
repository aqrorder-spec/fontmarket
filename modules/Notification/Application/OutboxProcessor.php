<?php

declare(strict_types=1);

namespace Modules\Notification\Application;

use Common\Events\EventDispatcher;
use Common\Time\Clock;
use DateTimeImmutable;
use Modules\Notification\Config\NotificationRules;
use Modules\Notification\Domain\Contracts\OutboxEventRepositoryInterface;
use Throwable;

/**
 * Outbox drain processor (ADR-0011; PRD §6.13, invariant 15).
 *
 * `process()` is the body of `spark outbox:process` (scheduled everyMinute
 * in Config\Tasks): it selects due rows, claims each with its own lease,
 * replays each one to the in-process EventDispatcher under its ORIGINAL
 * event name (subscribers — License issuance, Notification email dispatch,
 * Analytics — see the same contract they would on a live dispatch), and
 * records the outcome:
 *
 *   success  → status 'processed' (terminal);
 *   failure  → attempts++ and either 'failed' (terminal, after
 *              OUTBOX_MAX_ATTEMPTS tries) or back to 'pending' with
 *              next_attempt_at = now + BACKOFF_BASE_SECONDS^attempts seconds
 *              (exponential backoff); last_error truncated to 500 chars.
 *
 * PM5-REM-02 (PM-AUD-05 PM5-NOT-02b): the three terminal writes are
 * FENCED with the claimant's lease (`WHERE status='processing' AND
 * next_attempt_at = <this drain's lease>`) — a stale drain slower than
 * its 300 s lease whose rows were re-claimed by a newer drain moves
 * NOTHING, and markProcessed runs OUTSIDE the dispatch try: a DB failure
 * there ABORTS the drain loudly (never a handleFailure miscount) and the
 * row recovers by its lease — the email subscriber's dedupe gate makes
 * that recovery safe (a double dispatch lands no second email).
 *
 * Crash recovery: a row claimed by a drain that died mid-flight stays in
 * 'processing' with a lease (next_attempt_at); once the lease elapses the
 * row becomes due again — the drain is idempotent, so re-processing is safe.
 *
 * NEEDS_REVIEW (ADR-0014): PRD §6.13 specifies queue-backed dispatch. The
 * codeigniter4/queue package is required in composer.json but has no vendor
 * tree in this authoring sandbox (WAV-01), so the MVP drains synchronously
 * inside the scheduled command. Swapping this loop for a queue-backed worker
 * is the post-install integration step; the queue package API is
 * intentionally NOT guessed here.
 */
final class OutboxProcessor
{
    public function __construct(
        private readonly OutboxEventRepositoryInterface $events,
        private readonly EventDispatcher $dispatcher,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Drain up to $limit due rows; returns the number of rows published
     * successfully this pass.
     */
    public function process(int $limit = NotificationRules::OUTBOX_BATCH): int
    {
        $limit     = max(1, $limit);
        $processed = 0;

        foreach ($this->events->findDue($limit, $this->clock->now()) as $event) {
            $id = (int) $event->id;

            // ATOMIC claim with a lease (audit OUT-001, wave 3): exactly
            // one drain wins a scanned row — a lost claim skips the row
            // this pass (never republishes under a foreign claim); crash
            // recovery re-selects the row once the lease elapses.
            $now        = $this->clock->now();
            $leaseUntil = $now->modify(
                sprintf('+%d seconds', NotificationRules::PROCESSING_LEASE_SECONDS),
            );

            if (! $this->events->claim($id, $now, $leaseUntil)) {
                continue;
            }

            try {
                $replayed = ReplayedDomainEvent::fromOutboxEvent($event);
                $this->dispatcher->dispatch($replayed);
            } catch (Throwable $failure) {
                // Subscriber failure is the row's failure: retried with
                // backoff until the attempts budget is exhausted.
                $this->handleFailure($id, $event->attempts + 1, $failure, $leaseUntil);

                continue;
            }

            // PM5-REM-02 (PM5-NOT-02b): the terminal write runs OUTSIDE the
            // dispatch try — a DB failure here ABORTS the drain loudly (the
            // row recovers by its lease; the dedupe gates make that safe),
            // and the write itself is FENCED with this claim's lease: a
            // stale drain fenced out moves NOTHING (a newer claim owns the
            // row) and the row is skipped this pass, never re-counted.
            if (! $this->events->markProcessed($id, $leaseUntil)) {
                log_message(
                    'warning',
                    '[outbox] row {id} fenced out at its terminal write: a newer claim owns it',
                    ['id' => $id],
                );

                continue;
            }

            $processed++;
        }

        return $processed;
    }

    /**
     * PM-RIDER-03 (PM5-NOT-04 tooling half): force ONE row through the
     * SAME drain machinery — the operator replay path (spark
     * outbox:replay), for a dead letter whose subscriber bug was fixed, a
     * pending row sitting in its backoff window, or an audit re-notify.
     *
     * The claim is claimForReplay (every status except an ACTIVE foreign
     * lease — a live drain's row stays untouchable, the PM5-REM-02 fence),
     * and consumes one attempts budget like any claim. The dispatch and
     * the fenced terminal writes are EXACTLY process()'s — the replay
     * never invents its own semantics; the subscribers' dedupe gates make
     * the redelivery safe (PM5-REM-02's standing posture).
     *
     * @return bool false when the row is unknown or held by an active lease
     */
    public function replayOne(int $id): bool
    {
        $event = $this->events->findById($id);

        if ($event === null) {
            return false;
        }

        $now        = $this->clock->now();
        $leaseUntil = $now->modify(
            sprintf('+%d seconds', NotificationRules::PROCESSING_LEASE_SECONDS),
        );

        if (! $this->events->claimForReplay($id, $now, $leaseUntil)) {
            return false;
        }

        try {
            $replayed = ReplayedDomainEvent::fromOutboxEvent($event);
            $this->dispatcher->dispatch($replayed);
        } catch (Throwable $failure) {
            $this->handleFailure($id, $event->attempts + 1, $failure, $leaseUntil);

            return true;
        }

        if (! $this->events->markProcessed($id, $leaseUntil)) {
            log_message(
                'warning',
                '[outbox] row {id} fenced out at its terminal write: a newer claim owns it',
                ['id' => $id],
            );

            return true;
        }

        return true;
    }

    private function handleFailure(int $id, int $attempts, Throwable $failure, DateTimeImmutable $lease): void
    {
        // VARCHAR(500) column budget; mb-safe truncation.
        $lastError = mb_substr($failure->getMessage(), 0, 500);

        if ($attempts >= NotificationRules::OUTBOX_MAX_ATTEMPTS) {
            $this->fencedWrite(
                $this->events->markFailed($id, $attempts, $lastError, $lease),
                $id,
                'markFailed',
            );

            return;
        }

        $backoffSeconds = NotificationRules::BACKOFF_BASE_SECONDS ** $attempts;
        $nextAttemptAt  = $this->clock->now()->modify(sprintf('+%d seconds', $backoffSeconds));

        $this->fencedWrite(
            $this->events->reschedule($id, $attempts, $nextAttemptAt, $lastError, $lease),
            $id,
            'reschedule',
        );
    }

    /**
     * PM5-REM-02 (PM5-NOT-02b): a fenced-out failure write (a newer claim
     * owns the row) is a WARNING, never an exception — the row stays with
     * its new owner and this pass simply stops touching it.
     */
    private function fencedWrite(bool $moved, int $id, string $write): void
    {
        if (! $moved) {
            log_message(
                'warning',
                '[outbox] row {id} fenced out at {write}: a newer claim owns it',
                ['id' => $id, 'write' => $write],
            );
        }
    }
}
