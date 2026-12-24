<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Contracts;

use Modules\Payment\Domain\Entities\Refund;
use Modules\Payment\Domain\Enums\RefundStatus;

/**
 * Refund persistence (PAY-007; PRD §10.7 refunds).
 *
 * Refunds are SEPARATE movements: rows are never deleted and never
 * rewrite the original payment transaction; the status machine
 * (requested -> approved|processed|rejected) is guarded upstream by the
 * application command through TransitionGuard.
 *
 * Cumulative bound (audit PAY-002, wave 3): refundedTotalMinorFor()
 * answers the reserved-money total — every refund row that is not
 * rejected (a requested refund RESERVES the money until explicitly
 * rejected); the command layer bounds a new refund against the paid
 * total minus this reservation.
 *
 * P1-RF-02 follow-up (retry & recovery): the identity-locking read
 * lockByReference() is the F-04 refund-row anchor for the retry /
 * recovery / manual-resolution lanes (a plain consistent read after a
 * REPEATABLE-READ snapshot must never decide canonical retry state);
 * updateRetryMetadata() persists the operational lease/attempt state
 * (never a financial mutation); recordProviderRefundId() anchors a
 * provider movement onto an UNRESOLVED reservation without a status
 * transition, so the recovery lane can later GET the exact resource.
 *
 * @covers PAY-002 PAY-007
 */
interface RefundRepositoryInterface
{
    /** Persist a new refund row (status 'requested'); returns the id. */
    public function insert(Refund $refund): int;

    public function find(int $refundId): ?Refund;

    /** By public 'RF-...' reference. */
    public function findByReference(string $refundRef): ?Refund;

    /**
     * By the provider-side refund identity (the composite UNIQUE
     * (provider, provider_refund_id) anchor — audit PAY-006, wave 3):
     * the row previously recorded for a provider refund movement, null
     * when this movement is fresh. A webhook replay carrying a DIFFERENT
     * provider_event id for an already-recorded refund resolves here
     * instead of racing the insert.
     */
    public function findByProviderRefundId(string $provider, string $providerRefundId): ?Refund;

    /** @return list<Refund> refund history for one order */
    public function listForOrder(int $orderId): array;

    /**
     * Cumulative-refund reservation total for one verified payment
     * transaction: SUM(amount_minor) over every refund row whose status
     * is NOT 'rejected' (requested/approved/processed rows reserve the
     * money; a rejection releases its reservation).
     */
    /**
     * F-04 (financial P0 wave): the OPEN refund reservations of a payment
     * transaction (status requested|approved — the in-flight manual
     * operations whose provider refund id is not yet recorded). The
     * webhook lane converges a provider-confirmed movement onto its
     * matching open manual operation instead of creating a competing
     * second reservation for the same money.
     *
     * @return list<Refund> oldest first
     */
    public function findOpenForTransaction(int $paymentTransactionId): array;

    public function refundedTotalMinorFor(int $paymentTransactionId): int;

    /**
     * The ONLY post-insert mutation: status (+ provider refund id and
     * processed_at when the transition carries them); guarded upstream
     * through TransitionGuard by the application command.
     */
    public function updateStatus(
        int $refundId,
        RefundStatus $to,
        ?string $providerRefundId,
        ?string $processedAt,
    ): void;

    /**
     * P1-RF-02 follow-up: identity-locking read of the reservation by its
     * public reference (SELECT ... FOR UPDATE on MySQLi; the advisory
     * read on SQLite). The F-04 refund-row anchor — the retry/recovery
     * lanes re-read CANONICAL state through this seam inside their
     * boundary, never a snapshot-consistent plain read.
     */
    public function lockByReference(string $refundRef): ?Refund;

    /**
     * P1-RF-02 follow-up: persist the operational retry/lease metadata
     * (first_provider_request_at — write-once, never reset; attempt count
     * + last attempt; the lease claim token/expiry, null lease = clear).
     * Operational state only — no financial identity of the row moves.
     */
    public function updateRetryMetadata(
        int $refundId,
        ?string $firstProviderRequestAt,
        int $retryAttempts,
        ?string $lastAttemptAt,
        ?string $retryLeaseToken,
        ?string $retryLeaseExpiresAt,
    ): void;

    /**
     * P1-FIN-RR-01 (financial P1 remediation — lease fencing): the
     * COMPARE-AND-SET lease release. Clears ONLY the two lease columns
     * and ONLY when the stored token still equals the caller's — a
     * single atomic conditional UPDATE (never read-then-write), so a
     * STALE worker (its lease expired and was reclaimed with a fresh
     * token) can never delete the newer worker's lease, and never
     * touches retry_attempts / last_attempt_at /
     * first_provider_request_at (the active owner's metadata stands).
     *
     * Returns whether a row changed: zero affected rows = the token no
     * longer owns the lease — the caller MUST treat that as a stale
     * claim, never as a successful release.
     */
    public function releaseLeaseIfOwned(int $refundId, string $expectedToken): bool;

    /**
     * P1-RF-02 follow-up: anchor the provider movement id onto an
     * UNRESOLVED (still open) reservation without any status transition
     * — the unknown-status POST answer or the recovery lane's lookup
     * result, so a later recovery can GET the exact resource.
     */
    public function recordProviderRefundId(int $refundId, string $providerRefundId): void;

    /**
     * P1-RF-02 follow-up: the OPEN reservations eligible for the
     * reconciliation scan (status requested|approved, oldest first,
     * bounded) — the reconcile-refunds workflow's input.
     *
     * @return list<Refund>
     */
    public function listOpenForReconciliation(int $limit): array;
}
