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
