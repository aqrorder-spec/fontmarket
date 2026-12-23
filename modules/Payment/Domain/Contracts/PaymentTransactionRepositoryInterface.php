<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Contracts;

use Modules\Payment\Domain\Entities\PaymentTransaction;

/**
 * Payment transaction persistence (PAY-003/PAY-004/PAY-007; PRD §10.7
 * payment_transactions).
 *
 * (provider, provider_txn_id) uniqueness is backed by the composite
 * UNIQUE index since ADR-0028 (audit DB-PAY-001) — the domain-side
 * find-then-insert guard stays the fast path, the index the race
 * backstop, and the lookup is provider-scoped.
 *
 * @covers PAY-003 PAY-004 PAY-007
 */
interface PaymentTransactionRepositoryInterface
{
    /** Persist a new transaction row (status as carried by the entity). */
    public function insert(PaymentTransaction $transaction): int;

    public function find(int $transactionId): ?PaymentTransaction;

    /** The transaction recorded for an attempt (null when none exists). */
    public function findForAttempt(int $attemptId): ?PaymentTransaction;

    /** Provider-scoped lookup by the provider transaction reference (uniqueness basis, ADR-0028). */
    public function findByProviderTxnId(string $provider, string $providerTxnId): ?PaymentTransaction;

    /** The verified transaction of an order (refund precondition, PAY-007). */
    public function findVerifiedForOrder(int $orderId): ?PaymentTransaction;

    /**
     * pending -> verified (guarded upstream through TransitionGuard by
     * the application command); stamps provider_txn_id + verified_at.
     */
    public function markVerified(int $transactionId, string $providerTxnId, string $verifiedAt): void;

    /** pending -> failed (guarded upstream through TransitionGuard). */
    public function markFailed(int $transactionId): void;

    /**
     * Reconciliation guard: verified transaction existence for an attempt.
     */
    public function findVerifiedForAttempt(int $attemptId): ?PaymentTransaction;
}
