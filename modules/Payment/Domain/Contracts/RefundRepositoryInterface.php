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
}
