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
use Modules\Payment\Application\Commands\FinalizeRefundOperation;
use Modules\Payment\Application\Commands\SettlePaymentSucceeded;
use Modules\Payment\Application\DTO\FinalizeRefund;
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
 *         refund_processed -> P1-RF-02 EXACT CORRELATION LANE (Batch B):
 *           the payment-transaction anchor + webhook-row lock + movement
 *           replay pre-check + correlation by the marketplace refundRef
 *           (custom_id / refund-resource lookup) -> the matched OPEN
 *           operation closes processed + markRefundPartial/markRefundFull
 *           by amount vs the locked transaction's paid total +
 *           finance.refund_processed event + audit; UNKNOWN or
 *           CONTRADICTORY correlation -> the visible
 *           payment.refund_unmatched reconciliation record (never an
 *           amount-based selection, never a new row);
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

    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly SettlePaymentSucceeded $settlement,
        private readonly OrderSnapshotQueryInterface $orderSnapshot,
        private readonly OrderStatusMutationInterface $orderStatus,
        private readonly PaymentAttemptRepositoryInterface $attempts,
        private readonly PaymentTransactionRepositoryInterface $transactions,
        private readonly PaymentWebhookEventRepositoryInterface $webhookEvents,
        private readonly RefundRepositoryInterface $refunds,
        private readonly FinalizeRefundOperation $finalizer,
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

        // P1-RF-02 (financial P1 follow-up, Batch B): refund events
        // correlate by OPERATION IDENTITY — the refund lane resolves its
        // payment transaction through the movement / custom reference /
        // capture ladder and NEVER through the order-reference lookup or
        // an amount match (amount is not an operation identity).
        if ($event->eventKind === self::KIND_REFUND_PROCESSED) {
            return $this->applyRefundProcessed($webhookEventId, $event);
        }

        // (4) Order match by the provider's order reference (payment
        // events — custom_id carries the order number there).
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

        $amountMatches = $event->amountMinor === $expectedMinor;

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
    // refund_processed — P1-RF-02 exact correlation ladder (Batch B)
    // ------------------------------------------------------------------

    /**
     * The refund lane: EXACT correlation replaces the historical
     * amount-based convergence (P1-RF-02, financial P1 follow-up Batch
     * B; ADR-0033). The ladder (instruction §3.4 #6):
     *
     *   1. the movement id is mandatory (provider refund identity);
     *   2. when the event omits the custom reference, resolve it through
     *      the provider refund-resource lookup (GET .../refunds/{id}) —
     *      OUTSIDE any DB transaction (provider I/O discipline; a
     *      transient failure rethrows: the controller replies 5xx, the
     *      provider redelivers, the intake row stays undispositioned);
     *   3. inside ONE boundary, with the F-04 anchor discipline intact
     *      (payment-transaction row FIRST, then the webhook row):
     *      movement replay pre-check -> exact correlation by refundRef
     *      (the row must be open, of THIS provider/transaction, with
     *      amount + currency agreement and no competing movement) -> the
     *      converged row closes processed;
     *      anything UNKNOWN or CONTRADICTORY lands in the VISIBLE
     *      unmatched-provider-refund reconciliation arm — recorded,
     *      audited, NO state change, never a guess, and NEVER a
     *      first-same-amount selection.
     *
     * The lane never creates refund rows (rows come from the reservation
     * boundary or manual reconciliation) and never resolves the order by
     * the webhook's order reference — identity first, amount nowhere.
     */
    private function applyRefundProcessed(int $webhookEventId, VerifiedPaymentEvent $event): WebhookOutcome
    {
        $provider   = $this->gateway->provider();
        $movementId = $event->providerRefundId !== null && $event->providerRefundId !== ''
            ? $event->providerRefundId
            : ($event->providerTxnId !== '' ? $event->providerTxnId : null);

        if ($movementId === null || $movementId === '') {
            log_message(
                'error',
                '[payment] refund_processed webhook {eventId} carries no provider refund movement identity (recorded only).',
                ['eventId' => $event->providerEventId],
            );

            $this->webhookEvents->markProcessed($webhookEventId, $this->clock->nowString());

            return WebhookOutcome::noEffect($event->eventKind, $event->orderReference);
        }

        // --- Phase 1 (OUTSIDE any DB transaction): correlation resolution ---
        $customId  = $event->customId;
        $captureId = $event->providerCaptureId;

        if ($customId === null) {
            // The webhook omits the custom reference — resolve the refund
            // RESOURCE by the movement id (instruction §3.4 #4): custom_id
            // plus the original capture come back from the provider. NEVER
            // amount matching; a transient lookup failure rethrows so the
            // provider redelivers the whole event (the intake row stays
            // undispositioned — the resume protocol owns the re-run).
            //
            // P1-RF-02 follow-up (WP-6): the resource is only usable when
            // it EXACTLY agrees with the verified webhook event — movement
            // id, amount, currency, and (when both carry it) the original
            // capture. A contradictory resource is UNMATCHED (never
            // accepted because the local amount happens to agree).
            try {
                $resource = $this->gateway->refundResource($movementId);
            } catch (GatewayUnavailable $unavailable) {
                log_message(
                    'error',
                    '[payment] refund-resource lookup for movement {refund} failed on event {eventId} — surfacing for provider redelivery.',
                    ['refund' => $movementId, 'eventId' => $event->providerEventId],
                );

                throw $unavailable;
            }

            if ($resource !== null) {
                $resourceContradictory = $resource->refundId !== $movementId
                    || $resource->amountMinor !== $event->amountMinor
                    || $resource->currency !== $event->currency
                    || ($resource->captureId !== null && $captureId !== null && $resource->captureId !== $captureId);

                if ($resourceContradictory) {
                    // A contradictory resource is held as an unmatched case
                    // — the movement stays visible for reconciliation; the
                    // disposition + audit commit atomically with the
                    // no-local-anchor boundary below.
                    log_message(
                        'error',
                        '[payment] refund resource for movement {refund} contradicts the webhook event {eventId} (amount/currency/capture/identity) — unmatched.',
                        ['refund' => $movementId, 'eventId' => $event->providerEventId],
                    );

                    return $this->disposeUnmatchedRefund(
                        $webhookEventId,
                        $event,
                        $movementId,
                        null, // the resource's custom id stays UNTRUSTED
                        $captureId,
                        'resource-contradictory',
                        null, // no transaction anchor was trusted
                    );
                }

                $customId  = $resource->customId;
                $captureId = $captureId ?? $resource->captureId;
            }
        }

        // Advisory identity pre-reads (the boundary re-reads canonically):
        // the refund row by reference first, else the payment transaction
        // by the original capture.
        $transactionId = null;

        if ($customId !== null && $customId !== '') {
            $candidate = $this->refunds->findByReference($customId);

            if ($candidate !== null) {
                $transactionId = (int) $candidate->paymentTransactionId;
            }
        }

        if ($transactionId === null && $captureId !== null && $captureId !== '') {
            $transactionId = $this->advisoryTransactionIdForCapture($provider, $captureId);
        }

        if ($transactionId === null) {
            // No local anchor at all (unknown reference, unknown capture):
            // the unmatched reconciliation arm — disposition + audit
            // commit together inside their own boundary (P1-RF-02 follow-up,
            // WP-5: atomic even with no local payment-transaction anchor; a
            // failed audit write rolls the disposition back so provider
            // redelivery can resume).
            return $this->disposeUnmatchedRefund(
                $webhookEventId,
                $event,
                $movementId,
                $customId,
                $captureId,
                'no-local-anchor',
                null,
            );
        }

        return AtomicTransaction::run(
            'payment_webhook_events#' . $webhookEventId,
            function () use ($webhookEventId, $event, $provider, $movementId, $customId, $captureId, $transactionId): WebhookOutcome {
                // (0) F-04: the refund-cap anchor. The payment transaction
                // row locks FIRST — a concurrent manual refund holds this
                // same lock while inserting its reservation, so every
                // canonical re-read below is serialized behind it.
                $lockedTransaction = $this->transactions->lockForUpdate($transactionId);

                if ($lockedTransaction === null) {
                    throw new \RuntimeException(sprintf(
                        'payment_transactions#%d vanished between lookup and the refund lane.',
                        $transactionId,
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
                $recorded = $this->refunds->findByProviderRefundId($provider, $movementId);

                if ($recorded !== null) {
                    log_message(
                        'info',
                        '[payment] refund movement "{refund}" already recorded (event {eventId} recorded only).',
                        ['refund' => $movementId, 'eventId' => $event->providerEventId],
                    );

                    $this->webhookEvents->markProcessed($webhookEventId, $this->clock->nowString());

                    return WebhookOutcome::noEffect($event->eventKind, $event->orderReference);
                }

                // (c) EXACT correlation: the custom reference must resolve
                // an OPEN local operation of THIS provider/transaction, with
                // amount + currency agreement, no competing movement, and
                // (when the event carries it) the same original capture.
                // The first same-amount open refund is NEVER the selector.
                $matched = null;
                $reason  = 'no-correlation-reference';

                if ($customId !== null && $customId !== '') {
                    $row = $this->refunds->findByReference($customId);

                    if ($row === null) {
                        $reason = 'unknown-reference';
                    } elseif ($row->provider !== $provider) {
                        $reason = 'provider-mismatch';
                    } elseif ((int) $row->paymentTransactionId !== (int) $lockedTransaction->id) {
                        $reason = 'transaction-mismatch';
                    } elseif ($captureId !== null && $captureId !== '' && $captureId !== $lockedTransaction->providerTxnId) {
                        $reason = 'capture-mismatch';
                    } elseif (! in_array($row->statusValue(), [RefundStatus::REQUESTED->value, RefundStatus::APPROVED->value], true)) {
                        $reason = 'operation-not-open';
                    } elseif ($row->providerRefundId !== null && $row->providerRefundId !== $movementId) {
                        $reason = 'movement-conflict';
                    } elseif ((int) $row->amountMinor !== $event->amountMinor || $row->currency !== $event->currency) {
                        $reason = 'amount-or-currency-mismatch';
                    } else {
                        $matched = $row;
                    }
                }

                if ($matched === null) {
                    // Inside the open boundary (payment-transaction anchor
                    // held): the disposition + audit commit with it — the
                    // atomic unmatched arm (WP-5).
                    return $this->writeUnmatchedDisposition(
                        $webhookEventId,
                        $event,
                        $movementId,
                        $customId,
                        $captureId,
                        $reason,
                    );
                }

                // (d) Convergence through THE canonical finalization path
                // (WP-4): the finalizer owns the guarded transition, the
                // order mutation, the ONE outbox event, the audit row, and
                // the webhook disposition — inside THIS boundary (nested
                // AtomicTransaction joins the outer one), with the event's
                // verified amount/currency + capture as the expected
                // identity. Its typed correlation refusal (defense in
                // depth beyond the ladder above) lands in the unmatched arm.
                try {
                    $this->finalizer->finalize(new FinalizeRefund(
                        refundRef: $matched->refundRef,
                        paymentTransactionId: (int) $lockedTransaction->id,
                        providerRefundId: $movementId,
                        to: RefundStatus::PROCESSED,
                        expectedAmountMinor: $event->amountMinor,
                        expectedCurrency: $event->currency,
                        providerCaptureId: $captureId,
                        webhookEventId: $webhookEventId,
                        origin: 'webhook',
                    ));
                } catch (Modules\Payment\Domain\Exceptions\RefundCorrelationMismatch $mismatch) {
                    log_message(
                        'error',
                        '[payment] finalizer refused webhook convergence for movement {movement} on event {eventId}: {msg}',
                        ['movement' => $movementId, 'eventId' => $event->providerEventId, 'msg' => $mismatch->getMessage()],
                    );

                    return $this->writeUnmatchedDisposition(
                        $webhookEventId,
                        $event,
                        $movementId,
                        $customId,
                        $captureId,
                        'finalizer-identity-mismatch',
                    );
                }

                return WebhookOutcome::processed($event->eventKind, $event->orderReference);
            },
        );
    }

    /**
     * The VISIBLE unmatched-provider-refund reconciliation arm (P1-RF-02,
     * instruction §3.4 #6; follow-up WP-5): correlation metadata missing or
     * contradictory — the webhook is dispositioned recorded-only with a
     * dedicated audit row carrying the provider movement/capture identities
     * (opaque ids and marketplace references ONLY — never payloads,
     * secrets, or buyer data). No refund row, no order mutation, no outbox
     * event: reconciliation owns the resolution, nothing is guessed here.
     *
     * disposeUnmatchedRefund() is the NO-LOCAL-ANCHOR entry: it opens its
     * OWN small AtomicTransaction (webhook-row lock -> processed_at
     * re-check -> disposition + audit commit TOGETHER) so an audit-write
     * failure rolls the disposition back and provider redelivery can
     * resume — the duplicate-delivery re-check makes it replay-safe.
     * When a local payment-transaction anchor EXISTS, the caller runs
     * inside the lane's boundary (txn lock -> webhook lock) and uses
     * writeUnmatchedDisposition() directly — the F-04 order preserved.
     */
    private function disposeUnmatchedRefund(
        int $webhookEventId,
        VerifiedPaymentEvent $event,
        string $movementId,
        ?string $customId,
        ?string $captureId,
        string $reason,
        ?int $transactionId,
    ): WebhookOutcome {
        return AtomicTransaction::run(
            'payment_webhook_events#' . $webhookEventId,
            function () use ($webhookEventId, $event, $movementId, $customId, $captureId, $reason): WebhookOutcome {
                $lockedEvent = $this->webhookEvents->lockForUpdate($webhookEventId);

                if ($lockedEvent !== null && $lockedEvent->processedAt !== null) {
                    // A parallel delivery already dispositioned this event:
                    // duplicate, ZERO effects re-run (including the audit).
                    return WebhookOutcome::duplicate($event->eventKind, $event->orderReference);
                }

                return $this->writeUnmatchedDisposition(
                    $webhookEventId,
                    $event,
                    $movementId,
                    $customId,
                    $captureId,
                    $reason,
                );
            },
        );
    }

    /**
     * The unmatched disposition WRITE (inside an open boundary only):
     * processed_at stamp + payment.refund_unmatched audit row commit
     * together — atomicity belongs to the caller's boundary.
     */
    private function writeUnmatchedDisposition(
        int $webhookEventId,
        VerifiedPaymentEvent $event,
        string $movementId,
        ?string $customId,
        ?string $captureId,
        string $reason,
    ): WebhookOutcome {
        log_message(
            'error',
            '[payment] refund_processed webhook {eventId} (movement {movement}, capture {capture}, reference {ref}) '
            . 'correlates to no open local operation ({reason}) — held for reconciliation.',
            [
                'eventId'  => $event->providerEventId,
                'movement' => $movementId,
                'capture'  => $captureId ?? '(none)',
                'ref'      => $customId ?? '(none)',
                'reason'   => $reason,
            ],
        );

        $this->webhookEvents->markProcessed($webhookEventId, $this->clock->nowString());

        $this->audit->record(
            'payment.refund_unmatched',
            'payment_webhook_event',
            $webhookEventId,
            [
                'provider'           => $this->gateway->provider(),
                'provider_event_id'  => $event->providerEventId,
                'provider_refund_id' => $movementId,
                'provider_capture_id' => $captureId,
                'custom_id'          => $customId,
                'amount_minor'       => $event->amountMinor,
                'currency'           => $event->currency,
                'reason'             => $reason,
            ],
        );

        return WebhookOutcome::noEffect($event->eventKind, $event->orderReference);
    }

    /** Advisory (pre-boundary) transaction id for a capture reference. */
    private function advisoryTransactionIdForCapture(string $provider, string $captureId): ?int
    {
        $transaction = $this->transactions->findByProviderTxnId($provider, $captureId);

        return $transaction === null ? null : (int) $transaction->id;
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
