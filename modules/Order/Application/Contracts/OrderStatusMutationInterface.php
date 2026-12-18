<?php

declare(strict_types=1);

namespace Modules\Order\Application\Contracts;

use DateTimeImmutable;

/**
 * Cross-module command seam: payment/fulfillment/refund-driven order
 * status mutations (PRD §6.6 status machine; invariant 12 — every
 * transition validates current state; actor permission is checked by the
 * CALLING module's use case, the state machine is guarded here).
 *
 * Order status machine (authoritative):
 *
 *   pending_payment -> paid -> fulfilled | completed
 *   pending_payment -> expired | cancelled | payment_failed
 *   paid -> partially_refunded | refunded | disputed
 *
 * Every method appends an order_status_histories row and the matching
 * order.* outbox event. Illegal transitions throw
 * Common\State\InvalidTransitionException; unknown orders throw the
 * module's OrderNotFound domain exception.
 *
 * Consumers: Payment (markPaid, markPaymentFailed, markRefundPartial/Full,
 * markDisputed),
 * License part 3 (markFulfilled after entitlement issuance), Checkout/
 * buyer self-cancel (markCancelled), scheduler expiry job (markExpired),
 * Admin (manual completion).
 *
 * FROZEN SEAM: adding methods later is backward-compatible; changing
 * these signatures is not.
 *
 * @covers PAY-001 PAY-007 LIC-003
 */
interface OrderStatusMutationInterface
{
    /**
     * pending_payment -> paid. $providerReference is the provider-side
     * transaction reference (stored on the payment side; the history row
     * context references it without storing provider secrets).
     */
    public function markPaid(int $orderId, string $providerReference, ?DateTimeImmutable $paidAt = null): void;

    /** pending_payment -> payment_failed (a failed ATTEMPT that ends the order's payment window). */
    public function markPaymentFailed(int $orderId, string $reason): void;

    /** pending_payment -> cancelled (buyer-initiated or support-initiated cancellation). */
    public function markCancelled(int $orderId, ?int $actorId, string $reason): void;

    /** pending_payment -> expired (payment-window expiry, scheduler-driven). */
    public function markExpired(int $orderId): void;

    /** paid -> partially_refunded (refund as a separate flow; history intact). */
    public function markRefundPartial(int $orderId, string $reason): void;

    /** paid -> refunded (terminal refund state). */
    public function markRefundFull(int $orderId, string $reason): void;

    /** paid -> disputed (chargeback; provider-dependent). */
    public function markDisputed(int $orderId, string $reason): void;

    /** paid -> fulfilled (entitlements issued; called by License part 3). */
    public function markFulfilled(int $orderId): void;

    /** fulfilled -> completed (terminal; manual/admin or policy-driven). */
    public function markCompleted(int $orderId): void;
}
