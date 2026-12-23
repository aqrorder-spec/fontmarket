<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\Identity\OpaqueId;
use Common\State\InvalidTransitionException;
use Common\State\TransitionGuard;
use Common\Time\Clock;
use Modules\Order\Application\Contracts\OrderSnapshotQueryInterface;
use Modules\Order\Application\Contracts\OrderStatusMutationInterface;
use Modules\Payment\Application\Commands\SettlePaymentSucceeded;
use Modules\Payment\Application\DTO\SettlementStatus;
use Modules\Payment\Application\DTO\WebhookOutcome;
use Modules\Payment\Domain\Contracts\Gateway\IncomingWebhook;
use Modules\Payment\Domain\Contracts\Gateway\VerifiedPaymentEvent;
use Modules\Payment\Domain\Contracts\PaymentAttemptRepositoryInterface;
use Modules\Payment\Domain\Contracts\PaymentGatewayInterface;
use Modules\Payment\Domain\Contracts\PaymentTransactionRepositoryInterface;
use Modules\Payment\Domain\Contracts\PaymentWebhookEventRepositoryInterface;
use Modules\Payment\Domain\Contracts\RefundRepositoryInterface;
use Modules\Payment\Domain\Entities\PaymentTransaction;
use Modules\Payment\Domain\Entities\PaymentWebhookEvent;
use Modules\Payment\Domain\Entities\Refund;
use Modules\Payment\Domain\Enums\PaymentAttemptStatus;
use Modules\Payment\Domain\Enums\PaymentTransactionStatus;
use Modules\Payment\Domain\Enums\RefundStatus;
use Modules\Payment\Domain\Events\PaymentFailed;
use Modules\Payment\Domain\Events\RefundProcessed;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use Common\Tx\AtomicTransaction;
use Throwable;

/**
 * Webhook processing use case (PAY-003/PAY-004/PAY-005).
 *
 * handle() steps:
 *   (1) adapter selection by provider id — unknown provider ->
 *       GatewayUnavailable (the controller replies 404);
 *   (2) gateway->verifyWebhook: signature first (PAY-003) — failure
 *       throws WebhookSignatureInvalid and the CALLER records the row
 *       with signature_valid=0 (recordInvalidWebhook) and replies 401;
 *   (3) idempotency anchor: UNIQUE provider_event_id — a re-delivered
 *       event whose row is already dispositioned (processed_at set)
 *       returns duplicate=true with NO business effect (PAY-004);
 *       a row left undispositioned by an interrupted run is resumed;
 *   (4) order match by the event's order reference (order number);
 *   (5) amount/currency cross-check against the committed order
 *       snapshot — mismatch -> recorded + logged, NO state change;
 *   (6) event kind dispatch:
 *         payment_succeeded -> THE shared settlement protocol
 *           (SettlePaymentSucceeded, session-19 F-10): attempt-row lock
 *           + canonical re-read + verified transaction upsert + attempt
 *           initiated|redirected -> succeeded + Order seam markPaid
 *           (pending_payment -> paid) + outbox payment.succeeded + audit
 *           'payment.verified_paid' + processed_at stamp — ALL inside ONE
 *           database transaction (invariant 15; the SAME protocol
 *           reconciliation settles through);
 *         payment_failed -> failed transaction + attempt failed +
 *           markPaymentFailed + payment.failed event + audit
 *           'payment.verified_failed';
 *         refund_processed -> refund row (separate movement, PAY-007) +
 *           markRefundPartial/markRefundFull by amount vs paid total +
 *           finance.refund_processed event + audit;
 *         unknown kind -> recorded + logged, no state change;
 *   (7) processed_at disposition marker stamped inside the same
 *       transaction as the effect (or with the no-op record).
 *
 * Whole flow is idempotent per provider_event_id; a second distinct
 * event confirming an ALREADY-verified transaction never re-marks the
 * order paid (the snapshot state gate + verified-transaction guard
 * below make replays safe).
 *
 * recordInvalidWebhook() is the caller-side companion for rejected
 * signatures (PAY-005: the rejected payload is stored REDACTED —
 * whitelist-rebuilt, never the raw body, never secrets).
 *
 * @covers PAY-003 PAY-004 PAY-005 PAY-007
 */
final class ProcessWebhook
{
    private const KIND_SUCCEEDED = 'payment_succeeded';

    private const KIND_FAILED = 'payment_failed';

    private const KIND_REFUND_PROCESSED = 'refund_processed';

    private const KINDS = [self::KIND_SUCCEEDED, self::KIND_FAILED, self::KIND_REFUND_PROCESSED];

    /** Refund reason carried into the order status history (refs only). */
    private const REFUND_REASON = 'refund_processed webhook';

    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly SettlePaymentSucceeded $settlement,
        private readonly OrderSnapshotQueryInterface $orderSnapshot,
        private readonly OrderStatusMutationInterface $orderStatus,
        private readonly PaymentAttemptRepositoryInterface $attempts,
        private readonly PaymentTransactionRepositoryInterface $transactions,
        private readonly PaymentWebhookEventRepositoryInterface $webhookEvents,
        private readonly RefundRepositoryInterface $refunds,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param array<string, string> $headers
     *
     * @throws GatewayUnavailable                             no adapter for this provider id
     * @throws \Modules\Payment\Domain\Exceptions\WebhookSignatureInvalid signature failure (caller records row)
     */
    public function handle(string $provider, array $headers, string $rawBody): WebhookOutcome
    {
        if ($provider !== $this->gateway->provider()) {
            throw GatewayUnavailable::forProvider($provider);
        }

        // (2) Signature verification + payload redaction (PAY-003/PAY-005).
        $event = $this->gateway->verifyWebhook(new IncomingWebhook($provider, $headers, $rawBody));

        // (3) Idempotency anchor: UNIQUE provider_event_id (PAY-004).
        $existing = $this->webhookEvents->findByProviderEventId($provider, $event->providerEventId);

        if ($existing !== null && $existing->processedAt !== null) {
            // Already dispositioned (business effect OR deliberate no-op):
            // a re-delivery never re-runs anything.
            return WebhookOutcome::duplicate($event->eventKind, $event->orderReference);
        }

        // Intake record: fresh row, or the undispositioned row of an
        // interrupted earlier run (processed_at NULL — resume it). A
        // concurrent delivery of the SAME event racing the insert hits
        // the UNIQUE provider_event_id anchor: re-read the canonical row
        // and follow the same resume path — never a raw DB error (F-10).
        // PAY-006 (wave 3): the re-read row may ALREADY be dispositioned —
        // the parallel delivery committed between our first read and
        // this re-read — so processed_at is RE-CHECKED before any dispatch.
        $webhookEventId = $existing !== null ? (int) $existing->id : null;

        if ($webhookEventId === null) {
            try {
                $webhookEventId = $this->webhookEvents->insert(PaymentWebhookEvent::received(
                    $provider,
                    $event->providerEventId,
                    $event->eventKind,
                    $event->rawRedactedPayload,
                    true,
                    $this->clock->nowString(),
                ));
            } catch (Throwable $intakeFailure) {
                $canonical = $this->webhookEvents->findByProviderEventId($provider, $event->providerEventId);

                if ($canonical === null) {
                    throw $intakeFailure;
                }

                // PAY-006: the canonical row is the SAME event — and if it
                // is already dispositioned, the parallel delivery carried
                // the business effect; this request is a duplicate and
                // must NEVER re-run the dispatch.
                if ($canonical->processedAt !== null) {
                    return WebhookOutcome::duplicate($event->eventKind, $event->orderReference);
                }

                $webhookEventId = (int) $canonical->id;
            }
        }

        return $this->dispatch($webhookEventId, $event);
    }

    /**
     * Rejected-signature companion (PAY-003/PAY-005): the caller invokes
     * this AFTER catching WebhookSignatureInvalid so the forensics row
     * lands with signature_valid=0. The stored payload is REDACTED —
     * whitelist-rebuilt from whatever parses, never the raw body.
     *
     * @param array<string, string> $headers
     */
    public function recordInvalidWebhook(string $provider, array $headers, string $rawBody): void
    {
        if ($provider !== $this->gateway->provider()) {
            // Unknown provider: nothing to record against a configured
            // adapter — the controller already replies 404.
            return;
        }

        $redacted = $this->redactBody($rawBody);

        try {
            $this->webhookEvents->insert(PaymentWebhookEvent::received(
                $provider,
                'rejected-' . OpaqueId::generate(),
                'signature_invalid',
                $redacted,
                false,
                $this->clock->nowString(),
            ));
        } catch (Throwable $failure) {
            log_message(
                'error',
                '[payment] could not record rejected-signature webhook from provider "{provider}": {msg}',
                ['provider' => $provider, 'msg' => $failure->getMessage()],
            );
        }
    }

    // ------------------------------------------------------------------
    // Dispatch
    // ------------------------------------------------------------------

    private function dispatch(int $webhookEventId, VerifiedPaymentEvent $event): WebhookOutcome
    {
        if (! in_array($event->eventKind, self::KINDS, true)) {
            log_message(
                'info',
                '[payment] webhook kind "{kind}" from provider "{provider}" recorded only (no state change).',
                ['kind' => $event->eventKind, 'provider' => $event->providerEventId],
            );

            $this->webhookEvents->markProcessed($webhookEventId, $this->clock->nowString());

            return WebhookOutcome::noEffect($event->eventKind, $event->orderReference);
        }

        // (4) Order match by the provider's order reference.
        $snapshot = $this->orderSnapshot->orderWithItemsByNumber($event->orderReference);

        if ($snapshot === null) {
            log_message(
                'error',
                '[payment] webhook order reference "{ref}" matches no order (event {eventId} recorded only).',
                ['ref' => $event->orderReference, 'eventId' => $event->providerEventId],
            );

            $this->webhookEvents->markProcessed($webhookEventId, $this->clock->nowString());

            return WebhookOutcome::noEffect($event->eventKind, $event->orderReference);
        }

        $order  = $snapshot->order;
        $orderId = $snapshot->id;

        // (5) Amount/currency cross-check against the committed snapshot.
        $expectedMinor = (int) ($order['total_minor'] ?? 0);
        $expectedCurrency = (string) ($order['currency'] ?? '');

        $amountMatches = $event->eventKind === self::KIND_REFUND_PROCESSED
            ? ($event->amountMinor > 0 && $event->amountMinor <= $expectedMinor)
            : $event->amountMinor === $expectedMinor;

        if (! $amountMatches || $event->currency !== $expectedCurrency) {
            log_message(
                'error',
                '[payment] webhook amount mismatch for order #{id} (expected {cur} {expected}, reported {rcur} {reported}); recorded only, no state change.',
                [
                    'id'        => $orderId,
                    'cur'       => $expectedCurrency,
                    'expected'  => $expectedMinor,
                    'rcur'      => $event->currency,
                    'reported'  => $event->amountMinor,
                ],
            );

            $this->webhookEvents->markProcessed($webhookEventId, $this->clock->nowString());

            return WebhookOutcome::noEffect($event->eventKind, $event->orderReference);
        }

        return match ($event->eventKind) {
            self::KIND_SUCCEEDED     => $this->applyPaymentSucceeded($webhookEventId, $event, $orderId),
            self::KIND_FAILED        => $this->applyPaymentFailed($webhookEventId, $event, $orderId),
            self::KIND_REFUND_PROCESSED => $this->applyRefundProcessed($webhookEventId, $event, $orderId, $expectedMinor),
        };
    }

    // ------------------------------------------------------------------
    // payment_succeeded
    // ------------------------------------------------------------------

    private function applyPaymentSucceeded(
        int $webhookEventId,
        VerifiedPaymentEvent $event,
        int $orderId,
    ): WebhookOutcome {
        $attempt = $this->attempts->latestForOrder($orderId);

        if ($attempt === null) {
            log_message(
                'error',
                '[payment] payment_succeeded webhook for order #{id} carries no payment attempt (event {eventId} recorded only).',
                ['id' => $orderId, 'eventId' => $event->providerEventId],
            );

            $this->webhookEvents->markProcessed($webhookEventId, $this->clock->nowString());

            return WebhookOutcome::noEffect($event->eventKind, $event->orderReference);
        }

        $existingTxn = $this->transactions->findForAttempt((int) $attempt->id);

        if ($existingTxn !== null && $existingTxn->status === PaymentTransactionStatus::VERIFIED) {
            // A second DISTINCT confirming event for an already-verified
            // transaction: the business effect is already in place — no
            // double markPaid, no second verified row (PAY-004 spirit).
            log_message(
                'info',
                '[payment] transaction for attempt #{attemptId} already verified; confirming event {eventId} recorded only.',
                ['attemptId' => $attempt->id, 'eventId' => $event->providerEventId],
            );

            $this->webhookEvents->markProcessed($webhookEventId, $this->clock->nowString());

            return WebhookOutcome::processed($event->eventKind, $event->orderReference);
        }

        if ($existingTxn === null) {
            // Domain-side (provider, provider_txn_id) uniqueness guard.
            $held = $this->transactions->findByProviderTxnId($attempt->provider, $event->providerTxnId);

            if ($held !== null) {
                log_message(
                    'error',
                    '[payment] provider txn "{txn}" already recorded for attempt #{held}; event {eventId} recorded only.',
                    ['txn' => $event->providerTxnId, 'held' => $held->attemptId, 'eventId' => $event->providerEventId],
                );

                $this->webhookEvents->markProcessed($webhookEventId, $this->clock->nowString());

                return WebhookOutcome::noEffect($event->eventKind, $event->orderReference);
            }
        }

        // Settlement through the SHARED serialization protocol
        // (session-19, F-10): the attempt-row lock + canonical re-read +
        // verified-transaction upsert + attempt/order/outbox/audit commit
        // — the SAME protocol reconciliation uses. The processed_at
        // disposition joins the settlement transaction through the
        // in-transaction callback. Failure rethrows: the controller
        // replies 5xx and the provider redelivers (unchanged posture).
        $result = $this->settlement->settle(
            attemptId: (int) $attempt->id,
            providerTxnId: $event->providerTxnId,
            providerEventId: $event->providerEventId,
            auditAction: 'payment.verified_paid',
            auditContext: ['provider_txn_id' => $event->providerTxnId, 'provider_event_id' => $event->providerEventId],
            withinTransaction: fn (): mixed => $this->webhookEvents->markProcessed(
                $webhookEventId,
                $this->clock->nowString(),
            ),
        );

        if ($result->status === SettlementStatus::ALREADY_SETTLED) {
            // Raced a concurrent settlement (webhook/reconciliation):
            // the canonical state carries the effect; disposition only.
            $this->webhookEvents->markProcessed($webhookEventId, $this->clock->nowString());
        }

        return WebhookOutcome::processed($event->eventKind, $event->orderReference);
    }

    // ------------------------------------------------------------------
    // payment_failed
    // ------------------------------------------------------------------

    private function applyPaymentFailed(
        int $webhookEventId,
        VerifiedPaymentEvent $event,
        int $orderId,
    ): WebhookOutcome {
        $attempt = $this->attempts->latestForOrder($orderId);

        if ($attempt === null) {
            log_message(
                'error',
                '[payment] payment_failed webhook for order #{id} carries no payment attempt (event {eventId} recorded only).',
                ['id' => $orderId, 'eventId' => $event->providerEventId],
            );

            $this->webhookEvents->markProcessed($webhookEventId, $this->clock->nowString());

            return WebhookOutcome::noEffect($event->eventKind, $event->orderReference);
        }

        $existingTxn = $this->transactions->findForAttempt((int) $attempt->id);

        if ($existingTxn !== null && $existingTxn->status === PaymentTransactionStatus::VERIFIED) {
            // The provider reports failure AFTER a verified success —
            // recorded only (a verified payment is never undone by this
            // event; chargebacks flow through markDisputed later).
            log_message(
                'error',
                '[payment] payment_failed webhook for already-verified transaction of order #{id} (event {eventId} recorded only).',
                ['id' => $orderId, 'eventId' => $event->providerEventId],
            );

            $this->webhookEvents->markProcessed($webhookEventId, $this->clock->nowString());

            return WebhookOutcome::noEffect($event->eventKind, $event->orderReference);
        }

        // PAY-003 (wave 3): the failed path now serializes EXACTLY like
        // the settlement protocol — webhook-row lock (PAY-006) + attempt-row
        // lock + canonical state re-read AFTER the lock, all inside ONE
        // three-valued-commit boundary (AtomicTransaction).
        return AtomicTransaction::run(
            'payment_webhook_events#' . $webhookEventId,
            function () use ($webhookEventId, $event, $orderId, $attempt): WebhookOutcome {
                // (a) Webhook-row serialization (PAY-006): a parallel
                // delivery of this event that already dispositioned it
                // lands here as a duplicate — ZERO effects re-run.
                $lockedEvent = $this->webhookEvents->lockForUpdate($webhookEventId);

                if ($lockedEvent !== null && $lockedEvent->processedAt !== null) {
                    return WebhookOutcome::duplicate($event->eventKind, $event->orderReference);
                }

                // (b) Attempt-row serialization (PAY-003): concurrent
                // failure/success writers block here until the first
                // boundary commits; the re-read is the canonical state.
                $locked = $this->attempts->lockForUpdate((int) $attempt->id);

                if ($locked === null) {
                    throw new \RuntimeException(sprintf(
                        'payment_attempts#%d vanished between scan and failure processing.',
                        (int) $attempt->id,
                    ));
                }

                // Canonical transaction re-read AFTER the lock: a racing
                // settlement may have verified the payment while we scanned.
                $canonicalTxn = $this->transactions->findForAttempt((int) $locked->id);

                if ($canonicalTxn !== null && $canonicalTxn->status === PaymentTransactionStatus::VERIFIED) {
                    log_message(
                        'error',
                        '[payment] payment_failed webhook raced a verified settlement for attempt #{attemptId} (event {eventId} recorded only).',
                        ['attemptId' => $locked->id, 'eventId' => $event->providerEventId],
                    );

                    $this->webhookEvents->markProcessed($webhookEventId, $this->clock->nowString());

                    return WebhookOutcome::noEffect($event->eventKind, $event->orderReference);
                }

                // (c) Attempt: initiated|redirected -> failed (terminal); a
                // parallel failure delivery that already applied the move
                // closes as processed (the effect is in place — no second
                // write, no 5xx redelivery churn).
                if ($locked->status === PaymentAttemptStatus::FAILED) {
                    $this->webhookEvents->markProcessed($webhookEventId, $this->clock->nowString());

                    return WebhookOutcome::processed($event->eventKind, $event->orderReference);
                }

                TransitionGuard::assert(
                    $locked->statusValue(),
                    PaymentAttemptStatus::FAILED->value,
                    PaymentAttemptStatus::MAP,
                    'payment_attempts#' . (string) $locked->id,
                );

                // Failed transaction row (or pending -> failed transition).
                if ($canonicalTxn === null) {
                    $transactionId = $this->transactions->insert(
                        PaymentTransaction::recordFailed(
                            attemptId: (int) $locked->id,
                            provider: $locked->provider,
                            providerTxnId: $event->providerTxnId,
                            providerEventId: $event->providerEventId,
                            orderId: $orderId,
                            amountMinor: $event->amountMinor,
                            currency: $event->currency,
                        ),
                    );
                } else {
                    TransitionGuard::assert(
                        $canonicalTxn->statusValue(),
                        PaymentTransactionStatus::FAILED->value,
                        PaymentTransactionStatus::MAP,
                        'payment_transactions#' . (string) $canonicalTxn->id,
                    );

                    $this->transactions->markFailed((int) $canonicalTxn->id);

                    $transactionId = (int) $canonicalTxn->id;
                }

                $this->attempts->updateStatus((int) $locked->id, PaymentAttemptStatus::FAILED);

                // Order: pending_payment -> payment_failed (the failed
                // attempt ends the order's payment window) — same boundary.
                try {
                    $this->orderStatus->markPaymentFailed($orderId, 'provider reported payment_failed');
                } catch (InvalidTransitionException $exception) {
                    log_message(
                        'info',
                        '[payment] order #{id} already past pending_payment ({msg}); failure recorded on the payment side only.',
                        ['id' => $orderId, 'msg' => $exception->getMessage()],
                    );
                }

                $this->webhookEvents->markProcessed($webhookEventId, $this->clock->nowString());

                $this->outbox->append(new PaymentFailed(
                    $orderId,
                    $locked->attemptRef,
                    $locked->provider,
                    $event->amountMinor,
                    $event->currency,
                    $this->clock->now(),
                ));

                $this->audit->record(
                    'payment.verified_failed',
                    'payment_transaction',
                    $transactionId,
                    [
                        'order_id'          => $orderId,
                        'attempt_ref'       => $locked->attemptRef,
                        'provider_txn_id'   => $event->providerTxnId,
                        'provider_event_id' => $event->providerEventId,
                        'amount_minor'      => $event->amountMinor,
                        'currency'          => $event->currency,
                    ],
                );

                return WebhookOutcome::processed($event->eventKind, $event->orderReference);
            },
        );
    }

    // ------------------------------------------------------------------
    // refund_processed
    // ------------------------------------------------------------------

    private function applyRefundProcessed(
        int $webhookEventId,
        VerifiedPaymentEvent $event,
        int $orderId,
        int $paidTotalMinor,
    ): WebhookOutcome {
        $transaction = $this->transactions->findVerifiedForOrder($orderId);

        if ($transaction === null) {
            log_message(
                'error',
                '[payment] refund_processed webhook for order #{id} without a verified transaction (event {eventId} recorded only).',
                ['id' => $orderId, 'eventId' => $event->providerEventId],
            );

            $this->webhookEvents->markProcessed($webhookEventId, $this->clock->nowString());

            return WebhookOutcome::noEffect($event->eventKind, $event->orderReference);
        }

        // PAY-006/PAY-002 (wave 3) + F-04 (financial P0 wave): the refund
        // lane runs inside ONE three-valued-commit boundary —
        // PAYMENT-TRANSACTION ROW LOCK FIRST (the shared refund-cap
        // anchor every refund entry point serializes on — documented lock
        // order: payment transaction row, then webhook row), webhook-row
        // lock (serializes a parallel delivery of the SAME event),
        // movement-replay pre-check (the composite UNIQUE (provider,
        // provider_refund_id) backs it physically), manual-operation
        // convergence (an in-flight manual refund for the same money
        // closes its row instead of creating a competing second
        // reservation), and the cumulative refund bound — all against the
        // canonical state.
        return AtomicTransaction::run(
            'payment_webhook_events#' . $webhookEventId,
            function () use ($webhookEventId, $event, $orderId, $paidTotalMinor, $transaction): WebhookOutcome {
                // (0) F-04: the refund-cap anchor. The payment transaction
                // row locks FIRST — a concurrent manual refund (or another
                // webhook refund) holds this same lock while inserting its
                // reservation, so the cumulative re-read below can never
                // miss it.
                $lockedTransaction = $this->transactions->lockForUpdate((int) $transaction->id);

                if ($lockedTransaction === null) {
                    throw new \RuntimeException(sprintf(
                        'payment_transactions#%d vanished between lookup and the refund lane.',
                        (int) $transaction->id,
                    ));
                }

                // (a) Webhook-row serialization (PAY-006): a parallel
                // delivery of this event that already dispositioned it
                // lands here as a duplicate — ZERO effects re-run.
                $lockedEvent = $this->webhookEvents->lockForUpdate($webhookEventId);

                if ($lockedEvent !== null && $lockedEvent->processedAt !== null) {
                    return WebhookOutcome::duplicate($event->eventKind, $event->orderReference);
                }

                // (b) Movement replay pre-check (PAY-006): a DIFFERENT
                // provider event id reporting the SAME provider refund
                // movement resolves to the row already recorded — the
                // composite unique holds it physically under a true race.
                $recorded = $this->refunds->findByProviderRefundId($transaction->provider, $event->providerTxnId);

                if ($recorded !== null) {
                    log_message(
                        'info',
                        '[payment] refund movement "{refund}" already recorded for order #{id} (event {eventId} recorded only).',
                        ['refund' => $event->providerTxnId, 'id' => $orderId, 'eventId' => $event->providerEventId],
                    );

                    $this->webhookEvents->markProcessed($webhookEventId, $this->clock->nowString());

                    return WebhookOutcome::noEffect($event->eventKind, $event->orderReference);
                }

                // (c) CUMULATIVE bound (PAY-002, wave 3): the reservation
                // model — the new refund must fit the unrefunded remainder.
                $refundedMinor = $this->refunds->refundedTotalMinorFor((int) $transaction->id);

                if ($event->amountMinor + $refundedMinor > $paidTotalMinor) {
                    // Over-refund webhook (a provider-side anomaly or a
                    // replay racing a manual refund): recorded only, NO
                    // state change — over-refunding stays impossible by
                    // construction.
                    log_message(
                        'error',
                        '[payment] refund_processed webhook for order #{id} exceeds the unrefunded remainder '
                        . '(reported {amount}, already refunded {refunded}, paid {paid}); event {eventId} recorded only.',
                        [
                            'id'       => $orderId,
                            'amount'   => $event->amountMinor,
                            'refunded' => $refundedMinor,
                            'paid'     => $paidTotalMinor,
                            'eventId'  => $event->providerEventId,
                        ],
                    );

                    $this->webhookEvents->markProcessed($webhookEventId, $this->clock->nowString());

                    return WebhookOutcome::noEffect($event->eventKind, $event->orderReference);
                }

                // F-04 (financial P0 wave) — CONVERGENCE: an in-flight
                // manual refund (status requested/approved, provider
                // refund id not yet recorded) for the SAME amount is the
                // SAME money movement this webhook confirms — close ITS
                // row (one refund operation, one reservation, never two
                // competing rows for one provider movement).
                $converged = null;

                foreach ($this->refunds->findOpenForTransaction((int) $transaction->id) as $open) {
                    if ((int) $open->amountMinor === $event->amountMinor) {
                        $converged = $open;
                        break;
                    }
                }

                if ($converged !== null) {
                    log_message(
                        'info',
                        '[payment] refund_processed webhook for order #{id} converges onto the open manual refund {ref} (same amount {amount}).',
                        ['id' => $orderId, 'ref' => $converged->refundRef, 'amount' => $event->amountMinor],
                    );

                    $refundId  = (int) $converged->id;
                    $refundRef = $converged->refundRef;
                } else {
                    // The refund is a SEPARATE movement (PAY-007): own row, own
                    // reference; the verified transaction is never rewritten.
                    // The provider is the transaction's (PAY-002 wave 3
                    // namespacing).
                    $refund = Refund::request(
                        refundRef: 'RF-' . OpaqueId::generate(),
                        paymentTransactionId: (int) $transaction->id,
                        orderId: $orderId,
                        amountMinor: $event->amountMinor,
                        currency: $event->currency,
                        provider: $transaction->provider,
                        reason: self::REFUND_REASON,
                        actorId: null,
                    );

                    $refundId  = $this->refunds->insert($refund);
                    $refundRef = $refund->refundRef;
                }

                // -> processed (provider-confirmed money movement). The
                // guard runs against the row's ACTUAL current state (a
                // converged manual row may be requested OR approved).
                $fromStatus = $converged !== null ? $converged->statusValue() : RefundStatus::REQUESTED->value;

                TransitionGuard::assert(
                    $fromStatus,
                    RefundStatus::PROCESSED->value,
                    RefundStatus::MAP,
                    'refunds#' . (string) $refundId,
                );

                $this->refunds->updateStatus(
                    $refundId,
                    RefundStatus::PROCESSED,
                    $event->providerTxnId,
                    $this->clock->nowString(),
                );

                // Order side: full refund closes the flow, partial keeps it
                // open (PRD §6.6); already-refunded orders log and skip.
                try {
                    if ($event->amountMinor >= $paidTotalMinor) {
                        $this->orderStatus->markRefundFull($orderId, self::REFUND_REASON);
                    } else {
                        $this->orderStatus->markRefundPartial($orderId, self::REFUND_REASON);
                    }
                } catch (InvalidTransitionException $exception) {
                    log_message(
                        'info',
                        '[payment] order #{id} already in a refund state ({msg}); refund row stands.',
                        ['id' => $orderId, 'msg' => $exception->getMessage()],
                    );
                }

                $this->webhookEvents->markProcessed($webhookEventId, $this->clock->nowString());

                $this->outbox->append(new RefundProcessed(
                    $refundRef,
                    $orderId,
                    $event->amountMinor,
                    $event->currency,
                    $this->clock->now(),
                ));

                $this->audit->record(
                    'finance.refund_processed',
                    'refund',
                    $refundId,
                    [
                        'refund_ref'    => $refundRef,
                        'order_id'      => $orderId,
                        'amount_minor'  => $event->amountMinor,
                        'currency'      => $event->currency,
                        'provider_txn_id' => $event->providerTxnId,
                    ],
                );

                return WebhookOutcome::processed($event->eventKind, $event->orderReference);
            },
        );
    }

    // ------------------------------------------------------------------
    // Shared plumbing
    // ------------------------------------------------------------------

    /**
     * Whitelist redaction for rejected payloads (PAY-005): rebuild from
     * the keys we are willing to store; unparseable bodies degrade to a
     * placeholder — the raw body is never stored or logged.
     */
    private function redactBody(string $rawBody): string
    {
        $decoded = json_decode($rawBody, true);

        if (! is_array($decoded)) {
            return '{"redacted":"unparsed"}';
        }

        $allowed = [
            'event_id', 'transaction_id', 'event_kind',
            'order_reference', 'amount_minor', 'currency',
        ];

        $redacted = [];

        foreach ($allowed as $key) {
            if (array_key_exists($key, $decoded)) {
                $redacted[$key] = $decoded[$key];
            }
        }

        $encoded = json_encode($redacted);

        return $encoded === false || $redacted === [] ? '{"redacted":"empty"}' : $encoded;
    }
}
