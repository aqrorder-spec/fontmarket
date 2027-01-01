<?php

declare(strict_types=1);

namespace Modules\Notification\Domain\Contracts;

use DateTimeImmutable;
use Modules\Notification\Domain\Entities\OutboxEvent;

/**
 * Persistence contract for outbox_events rows (PRD §6.13; ADR-0011).
 *
 * The transactional append path is DatabaseOutbox (it writes through the
 * SHARED connection so the insert joins the writer's open transaction);
 * this repository carries the drain side: selection, marking, and retries.
 */
interface OutboxEventRepositoryInterface
{
    /** Insert a row; returns the allocated id. */
    public function insert(OutboxEvent $event): int;

    public function findById(int $id): ?OutboxEvent;

    /**
     * PM-RIDER-03 (PM5-NOT-04 tooling half): lookup by the row's public
     * event_id ('OE-…' string) — the operator replay path's identifier.
     */
    public function findByEventId(string $eventId): ?OutboxEvent;

    /**
     * Rows ready for one drain pass, ordered by id ASC:
     *   - 'pending' rows with no retry deadline or a deadline that elapsed;
     *   - 'processing' rows whose lease elapsed (crash recovery).
     *
     * @return list<OutboxEvent>
     */
    public function findDue(int $limit, DateTimeImmutable $now): array;

    /**
     * Claim a row for this drain pass (lease = crash-recovery deadline) —
     * an ATOMIC claim (audit OUT-001, wave 3): the UPDATE is conditional on
     * the row still being claimable (status 'pending', or 'processing'
     * with an ELAPSED lease) and reports its affected-row count. Two
     * drains scanning the same due row: exactly one claim lands; the
     * loser gets false and SKIPS the row this pass (never republishes
     * under a foreign claim).
     *
     * @return bool true when this drain claimed the row
     */
    public function claim(int $id, DateTimeImmutable $now, DateTimeImmutable $leaseUntil): bool;

    /**
     * PM-RIDER-03 (PM5-NOT-04 tooling half): the operator replay claim —
     * unconditional by status EXCEPT an ACTIVE foreign lease (a row in
     * 'processing' with an un-elapsed lease belongs to a live drain and
     * stays untouchable); pending-in-backoff, processed, and failed (the
     * dead letter) rows are claimable, consuming one attempts budget like
     * any claim.
     *
     * @return bool true when the operator replay claimed the row
     */
    public function claimForReplay(int $id, DateTimeImmutable $now, DateTimeImmutable $leaseUntil): bool;

    /**
     * Publish succeeded — terminal. FENCED (PM5-REM-02, PM-AUD-05
     * PM5-NOT-02b): the write moves the row ONLY while it still holds
     * THIS claim (status 'processing' AND the claimant's lease) — a stale
     * drain whose lease was taken over by a newer claim moves NOTHING.
     *
     * @return bool true when this drain's claim moved the row to processed
     */
    public function markProcessed(int $id, DateTimeImmutable $lease): bool;

    /**
     * Terminal failure after OUTBOX_MAX_ATTEMPTS delivery tries. FENCED
     * with the claimant's lease like markProcessed.
     *
     * @return bool true when this drain's claim moved the row to failed
     */
    public function markFailed(int $id, int $attempts, string $lastError, DateTimeImmutable $lease): bool;

    /**
     * Failure retry: back to pending with an exponential-backoff deadline.
     * FENCED with the claimant's lease like markProcessed.
     *
     * @return bool true when this drain's claim moved the row to pending
     */
    public function reschedule(int $id, int $attempts, DateTimeImmutable $nextAttemptAt, string $lastError, DateTimeImmutable $lease): bool;
}
