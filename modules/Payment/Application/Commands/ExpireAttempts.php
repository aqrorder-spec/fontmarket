<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\State\TransitionGuard;
use Common\Time\Clock;
use Common\Tx\AtomicTransaction;
use Modules\Payment\Domain\Contracts\PaymentAttemptRepositoryInterface;
use Modules\Payment\Domain\Enums\PaymentAttemptStatus;

/**
 * Payment-attempt expiry for an expired order (F-02, financial P0 wave):
 * when the order-expiry sweep wins (pending_payment -> expired), the
 * order's still-open payment attempt is expired TOO — the ordinary
 * capture/reconciliation window closes on BOTH sides of the boundary, so
 * an expired order's attempt is never an ordinary capture candidate
 * afterwards.
 *
 * Protocol: the order's LATEST attempt, re-read LOCKED FOR UPDATE inside
 * ONE transaction; only guard-legal edges (initiated/redirected ->
 * expired) move; a terminal attempt is a no-op (the sweep is idempotent).
 * A late capture that arrives AFTER this closure settles through the
 * late-payment RECOVERY lane (the attempt keeps its terminal state —
 * the anomaly rides the recovery case).
 *
 * Single-row boundary: this command locks ONLY the payment attempt row
 * (the order row was already committed by the sweep's own markExpired
 * transaction before this runs) — no lock-order interaction with the
 * settlement's attempt -> order chain.
 *
 * @covers F-02 PAY-001
 */
final class ExpireAttempts
{
    /** Attempt states the sweep may still close (guard-legal to expired). */
    private const EXPIRABLE_STATUSES = [
        PaymentAttemptStatus::INITIATED,
        PaymentAttemptStatus::REDIRECTED,
    ];

    public function __construct(
        private readonly PaymentAttemptRepositoryInterface $attempts,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return bool TRUE when THIS call expired the attempt; FALSE when it
     *              was already terminal (idempotent re-run) or the order
     *              carries no attempt
     */
    public function expireForOrder(int $orderId): bool
    {
        $latest = $this->attempts->latestForOrder($orderId);

        if ($latest === null) {
            return false;
        }

        $attemptId = (int) $latest->id;

        return AtomicTransaction::run(
            'payment_attempts#' . $attemptId,
            function () use ($attemptId, $orderId): bool {
                // Locked re-read: the canonical post-lock state decides.
                $attempt = $this->attempts->lockForUpdate($attemptId);

                if ($attempt === null || ! in_array($attempt->status, self::EXPIRABLE_STATUSES, true)) {
                    // Terminal (settled/failed/expired/cancelled) or raced
                    // away: idempotent no-op, never a crash.
                    return false;
                }

                TransitionGuard::assert(
                    $attempt->statusValue(),
                    PaymentAttemptStatus::EXPIRED->value,
                    PaymentAttemptStatus::MAP,
                    'payment_attempts#' . $attemptId,
                );

                $this->attempts->updateStatus($attemptId, PaymentAttemptStatus::EXPIRED);

                $this->audit->record(
                    'payment.attempt_expired',
                    'payment_attempt',
                    $attemptId,
                    [
                        'order_id'    => $orderId,
                        'attempt_ref' => $attempt->attemptRef,
                        'from'        => $attempt->statusValue(),
                        'reason'      => 'order payment window elapsed',
                    ],
                );

                return true;
            },
        );
    }
}
