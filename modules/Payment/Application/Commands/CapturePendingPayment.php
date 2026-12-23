<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Commands;

use Modules\Order\Application\Contracts\OrderSnapshotQueryInterface;
use Modules\Payment\Application\Contracts\CapturePendingPaymentInterface;
use Modules\Payment\Application\DTO\CaptureOutcome;
use Modules\Payment\Domain\Contracts\PaymentAttemptRepositoryInterface;
use Modules\Payment\Domain\Contracts\PaymentGatewayInterface;
use Modules\Payment\Domain\Contracts\PaymentTransactionRepositoryInterface;
use Modules\Payment\Domain\Enums\PaymentAttemptStatus;
use Throwable;

/**
 * Capture-on-return use case (PAY-005, wave 4) — implements the frozen
 * cross-module seam CapturePendingPaymentInterface.
 *
 * WHY THIS EXISTS: the Orders-v2 flow creates sessions with
 * intent=CAPTURE and hands the buyer an approve link; the provider moves
 * the money ONLY when the merchant backend POSTs the capture. Before
 * wave 4 nothing in the codebase ever captured — a real PayPal checkout
 * could never complete.
 *
 * Protocol (mirrors ReconcilePayments, the closest peer):
 *   1. resolve the order's LATEST attempt (null -> no-effect);
 *   1b. F-02 ORDER ELIGIBILITY: the capture decision reads the CANONICAL
 *      ORDER state too — an expired/cancelled order is NOT a capture
 *      candidate (no provider capture call; the authoritative re-check
 *      rides the settlement's order-eligibility protocol);
 *   2. cheap idempotency pre-check OUTSIDE any lock: a verified
 *      transaction means the webhook lane (or an earlier landing) already
 *      closed the payment — already-settled, zero provider calls;
 *   3. only non-terminal attempts (initiated|redirected) may capture;
 *   4. the stored provider_reference column is the capture key (the
 *      InitiatePayment-persisted provider session id);
 *   5. capture through the gateway seam with the STABLE capture key
 *      ('cap-' + the attempt's own initiation idempotency key) — landing
 *      retries replay the SAME provider capture;
 *   6. trust posture identical to reconciliation: the reported
 *      amount/currency is cross-checked against the ATTEMPT row (the
 *      trusted snapshot both entry paths validated at initiation);
 *      mismatch -> no-effect, never settled;
 *   7. DECLINED or otherwise non-succeeded captures close as NO-EFFECT
 *      — the PAYMENT.CAPTURE.DENIED webhook lane owns the failed-lane
 *      state transitions (one serialized failure writer, never two);
 *   8. successes settle through SettlePaymentSucceeded — the shared
 *      serialization point (attempt-row lock + canonical re-read +
 *      verified-transaction upsert + attempt/order/outbox/audit commit)
 *      with the synthetic anchor 'capture-<reference>' so a later real
 *      webhook for the same payment short-circuits on its own anchor
 *      and never double-marks.
 *
 * GatewayUnavailable (transport, or 422 ORDER_NOT_APPROVED — the buyer
 * returned without approving) PROPAGATES: the caller (the return landing)
 * catches, logs, and still renders the payment status — the browser
 * landing is never proof of payment (PRD §6.6).
 *
 * @covers PAY-005
 */
final class CapturePendingPayment implements CapturePendingPaymentInterface
{
    /** Attempt states a capture may still act on (the payable window). */
    private const ACTIONABLE_STATUSES = [
        PaymentAttemptStatus::INITIATED,
        PaymentAttemptStatus::REDIRECTED,
    ];

    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly SettlePaymentSucceeded $settlement,
        private readonly PaymentAttemptRepositoryInterface $attempts,
        private readonly PaymentTransactionRepositoryInterface $transactions,
        private readonly OrderSnapshotQueryInterface $orderSnapshot,
    ) {
    }

    public function captureForOrder(int $orderId): CaptureOutcome
    {
        $attempt = $this->attempts->latestForOrder($orderId);

        if ($attempt === null) {
            return CaptureOutcome::noEffect('no-attempt');
        }

        $attemptId = (int) $attempt->id;

        // (1b) F-02 order eligibility: capture is ONLY for orders still
        // payable — an expired/cancelled order's captured-later money is
        // the webhook/reconciliation recovery lane's business, never a
        // fresh provider capture from this entry point.
        $orderStatus = (string) ($this->orderSnapshot->orderWithItems($orderId)?->order['status'] ?? '');

        if ($orderStatus !== 'pending_payment') {
            return CaptureOutcome::noEffect('order-' . ($orderStatus !== '' ? $orderStatus : 'missing'));
        }

        // (2) Cheap already-settled pre-check OUTSIDE the lock (the
        // locked re-read inside the settlement is the race-proof
        // authority — ReconcilePayments' exact posture).
        if ($this->transactions->findVerifiedForAttempt($attemptId) !== null) {
            return CaptureOutcome::alreadySettled();
        }

        // (3) Terminal attempts are the webhook/reconciliation lanes'
        // business — never re-captured here.
        if (! in_array($attempt->status, self::ACTIONABLE_STATUSES, true)) {
            return CaptureOutcome::noEffect('attempt-' . $attempt->statusValue());
        }

        // (4) The stored provider reference is the only capture key.
        $reference = $attempt->providerReference ?? '';

        if ($reference === '') {
            return CaptureOutcome::unresolved('no-provider-reference');
        }

        // (5) The stable capture key: provider-side request deduplication
        // across landing retries of the SAME attempt.
        $captureKey = 'cap-' . $attempt->idempotencyKey;

        $result = $this->gateway->capture($reference, $captureKey);

        // (6) Amount/currency cross-check before trusting the report.
        if ($result->amountMinor !== $attempt->amountMinor || $result->currency !== $attempt->currency) {
            log_message(
                'error',
                '[payment] capture-on-return amount mismatch for attempt {ref} (expected {cur} {expected}, provider reported {rcur} {reported}); no state change.',
                [
                    'ref'      => $attempt->attemptRef,
                    'cur'      => $attempt->currency,
                    'expected' => $attempt->amountMinor,
                    'rcur'     => $result->currency,
                    'reported' => $result->amountMinor,
                ],
            );

            return CaptureOutcome::noEffect('amount-mismatch');
        }

        // (7) Non-succeeded capture verdicts close as no-effect — the
        // PAYMENT.CAPTURE.DENIED webhook lane owns the failed-lane
        // protocol (attempt-row lock + canonical re-read + terminal
        // FAILED + order payment_failed).
        if ($result->status !== 'succeeded') {
            return CaptureOutcome::noEffect('provider-reported-' . $result->status);
        }

        // (8) Settlement through the SHARED serialization protocol.
        try {
            $settlement = $this->settlement->settle(
                attemptId: $attemptId,
                providerTxnId: $result->providerTxnId,
                providerEventId: 'capture-' . $reference,
                auditAction: 'payment.captured',
                auditContext: [
                    'provider_txn_id' => $result->providerTxnId,
                    'source'          => 'capture-on-return',
                ],
            );
        } catch (Throwable $failure) {
            log_message(
                'error',
                '[payment] capture-on-return settlement failed for attempt {ref}: {msg}',
                ['ref' => $attempt->attemptRef, 'msg' => $failure->getMessage()],
            );

            throw $failure;
        }

        if ($settlement->status === \Modules\Payment\Application\DTO\SettlementStatus::ALREADY_SETTLED) {
            // Raced the webhook/reconciliation between the pre-check and
            // the lock: the canonical state carries the effect.
            return CaptureOutcome::alreadySettled();
        }

        if ($settlement->status === \Modules\Payment\Application\DTO\SettlementStatus::LATE_RECOVERY) {
            // F-02: the capture (or the already-captured payment this
            // landing triggered) landed against an ineligible order —
            // the durable recovery case is committed; never a normal
            // capture answer.
            return CaptureOutcome::lateRecovery();
        }

        return CaptureOutcome::captured($result->providerTxnId);
    }
}
