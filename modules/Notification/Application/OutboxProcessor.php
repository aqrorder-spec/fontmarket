<?php

declare(strict_types=1);

namespace Modules\Notification\Application;

use Common\Events\EventDispatcher;
use Common\Time\Clock;
use Modules\Notification\Config\NotificationRules;
use Modules\Notification\Domain\Contracts\OutboxEventRepositoryInterface;
use Throwable;

/**
 * Outbox drain processor (ADR-0011; PRD §6.13, invariant 15).
 *
 * `process()` is the body of `spark outbox:process` (scheduled everyMinute
 * in Config\Tasks): it selects due rows, replays each one to the in-process
 * EventDispatcher under its ORIGINAL event name (subscribers — License
 * issuance, Notification email dispatch, Analytics — see the same contract
 * they would on a live dispatch), and records the outcome:
 *
 *   success  → status 'processed' (terminal);
 *   failure  → attempts++ and either 'failed' (terminal, after
 *              OUTBOX_MAX_ATTEMPTS tries) or back to 'pending' with
 *              next_attempt_at = now + BACKOFF_BASE_SECONDS^attempts seconds
 *              (exponential backoff); last_error truncated to 500 chars.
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

                $this->events->markProcessed($id);
                $processed++;
            } catch (Throwable $failure) {
                // Subscriber failure is the row's failure: retried with
                // backoff until the attempts budget is exhausted.
                $this->handleFailure($id, $event->attempts + 1, $failure);
            }
        }

        return $processed;
    }

    private function handleFailure(int $id, int $attempts, Throwable $failure): void
    {
        // VARCHAR(500) column budget; mb-safe truncation.
        $lastError = mb_substr($failure->getMessage(), 0, 500);

        if ($attempts >= NotificationRules::OUTBOX_MAX_ATTEMPTS) {
            $this->events->markFailed($id, $attempts, $lastError);

            return;
        }

        $backoffSeconds = NotificationRules::BACKOFF_BASE_SECONDS ** $attempts;
        $nextAttemptAt  = $this->clock->now()->modify(sprintf('+%d seconds', $backoffSeconds));

        $this->events->reschedule($id, $attempts, $nextAttemptAt, $lastError);
    }
}
