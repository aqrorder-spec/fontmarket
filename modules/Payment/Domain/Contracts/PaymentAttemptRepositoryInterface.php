<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Payment\Domain\Entities\PaymentAttempt;
use Modules\Payment\Domain\Enums\PaymentAttemptStatus;

/**
 * Payment attempt persistence (PAY-001/PAY-002; PRD §10.7
 * payment_attempts).
 *
 * Implementations MUST use explicit projections (no SELECT *), write
 * money rows exactly as handed by the entities (immutable after insert
 * except status), and support nested transactions for the command
 * layer.
 *
 * @covers PAY-001 PAY-002 PAY-006
 */
interface PaymentAttemptRepositoryInterface
{
    /** Persist a new attempt row; returns the generated id. */
    public function insert(PaymentAttempt $attempt): int;

    public function find(int $attemptId): ?PaymentAttempt;

    /** By public 'PA-...' reference (sandbox/debug lookups). */
    public function findByReference(string $attemptRef): ?PaymentAttempt;

    /**
     * Idempotency resolution: the attempt previously created under this
     * checkout key (UNIQUE column backs the lookup).
     */
    public function findByIdempotencyKey(string $idempotencyKey): ?PaymentAttempt;

    /** Most recent attempt for the order (PaymentStatusQuery basis). */
    public function latestForOrder(int $orderId): ?PaymentAttempt;

    /** @return list<PaymentAttempt> attempt history for one order (admin read) */
    public function listForOrder(int $orderId): array;

    /**
     * The ONLY post-insert mutation: status (guarded upstream through
     * TransitionGuard by the application command, never here).
     */
    public function updateStatus(int $attemptId, PaymentAttemptStatus $to): void;

    /**
     * Session-record write for the two-phase initiation (F-01, financial
     * P0 wave): stores the provider session reference + redirect URL +
     * refreshed expiry on the durable phase-A intent row.
     *
     * CONDITIONAL single-writer write: implementations update ONLY when
     * provider_reference IS still NULL and return TRUE when THIS call
     * recorded the session (affected-rows discipline — a parallel
     * recovery/retry that lost the race re-reads the winner's row and
     * gets FALSE). MUST be called inside the caller's open transaction;
     * the winner appends the payment.initiated outbox event + audit row
     * in the SAME transaction (the loser must not).
     *
     * This is the deliberate second post-insert mutation (reference
     * columns only; money/identity columns stay immutable) — the
     * pre-call intent row exists precisely so this write is a bounded,
     * idempotent, single-writer session recording.
     */
    public function recordSession(
        int $attemptId,
        string $providerReference,
        string $redirectUrl,
        string $expiresAt,
    ): bool;

    /**
     * Settlement serialization point (session-19, F-10): re-read the
     * attempt row LOCKED FOR UPDATE inside the CALLER'S open database
     * transaction. On MySQL/InnoDB this takes a row lock that every
     * concurrent settlement writer (webhook, reconciliation worker) must
     * wait for; the lock persists until the caller commits or rolls back.
     * The re-read returned here is the canonical post-lock state — the
     * verified-transaction lookup that follows it is race-free.
     *
     * Driver portability: the SQLite lane serializes writers at the
     * storage level, where this degrades to a plain re-read inside the
     * caller's transaction (still correct there).
     *
     * MUST be called inside an open transaction; returns null when the
     * row vanished (FK-protected in practice).
     */
    public function lockForUpdate(int $attemptId): ?PaymentAttempt;

    /**
     * Reconciliation scan input (PAY-006): attempts in a confirmable
     * state (initiated/redirected/succeeded) older than the cutoff,
     * oldest first.
     *
     * @return list<PaymentAttempt>
     */
    public function listReconcilableOlderThan(string $cutoffDatetime, int $limit): array;

    /**
     * Any-scope paginated listing for the future Admin monitor.
     *
     * @param array{status?: ?string, provider?: ?string, orderId?: ?int} $filters
     *
     * @return PageResult<array<string, mixed>> raw row projections (the application
     *                                              query maps them to DTOs)
     */
    public function listAttempts(array $filters, PageRequest $page): PageResult;
}
