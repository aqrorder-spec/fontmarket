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
use Modules\Payment\Domain\Events\PaymentSucceeded;
use Modules\Payment\Domain\Events\RefundProcessed;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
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
 *         payment_succeeded -> verified transaction upsert + attempt
 *           initiated|redirected -> succeeded + Order seam markPaid
 *           (pending_payment -> paid) + outbox payment.succeeded + audit
 *           'payment.verified_paid' — ALL inside ONE database
 *           transaction (invariant 15);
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
        // interrupted earlier run (processed_at NULL — resume it).
        $webhookEventId = $existing !== null
            ? (int) $existing->id
            : $this->webhookEvents->insert(PaymentWebhookEvent::received(
                $provider,
                $event->providerEventId,
                $event->eventKind,
                $event->rawRedactedPayload,
                true,
                $this->clock->nowString(),
            ));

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
            $held = $this->transactions->findByProviderTxnId($event->providerTxnId);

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

        $db = db_connect();
        $db->transBegin();

        try {
            // Verified transaction upsert (pending -> verified or direct
            // verified insert — both inside this transaction).
            if ($existingTxn === null) {
                $transactionId = $this->transactions->insert(
                    PaymentTransaction::recordVerified(
                        attemptId: (int) $attempt->id,
                        providerTxnId: $event->providerTxnId,
                        providerEventId: $event->providerEventId,
                        orderId: $orderId,
                        amountMinor: $event->amountMinor,
                        currency: $event->currency,
                        verifiedAt: $this->clock->nowString(),
                    ),
                );
            } else {
                TransitionGuard::assert(
                    $existingTxn->statusValue(),
                    PaymentTransactionStatus::VERIFIED->value,
                    PaymentTransactionStatus::MAP,
                    'payment_transactions#' . (string) $existingTxn->id,
                );

                $this->transactions->markVerified(
                    (int) $existingTxn->id,
                    $event->providerTxnId,
                    $this->clock->nowString(),
                );

                $transactionId = (int) $existingTxn->id;
            }

            // Attempt: initiated|redirected -> succeeded (terminal).
            if ($attempt->status !== PaymentAttemptStatus::SUCCEEDED) {
                TransitionGuard::assert(
                    $attempt->statusValue(),
                    PaymentAttemptStatus::SUCCEEDED->value,
                    PaymentAttemptStatus::MAP,
                    'payment_attempts#' . (string) $attempt->id,
                );

                $this->attempts->updateStatus((int) $attempt->id, PaymentAttemptStatus::SUCCEEDED);
            }

            // Order: pending_payment -> paid, INSIDE the same DB
            // transaction (frozen Order seam; its own history/outbox/
            // audit rows join this transaction via CI4 nesting).
            $this->markOrderPaid($orderId, $event->providerTxnId);

            $this->webhookEvents->markProcessed($webhookEventId, $this->clock->nowString());

            $this->outbox->append(new PaymentSucceeded(
                $orderId,
                $attempt->attemptRef,
                $attempt->provider,
                $event->amountMinor,
                $event->currency,
                $this->clock->now(),
            ));

            $this->audit->record(
                'payment.verified_paid',
                'payment_transaction',
                $transactionId,
                [
                    'order_id'         => $orderId,
                    'attempt_ref'      => $attempt->attemptRef,
                    'provider_txn_id'  => $event->providerTxnId,
                    'provider_event_id' => $event->providerEventId,
                    'amount_minor'     => $event->amountMinor,
                    'currency'         => $event->currency,
                ],
            );

            $db->transCommit();
        } catch (Throwable $failure) {
            $db->transRollback();

            throw $failure;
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

        $db = db_connect();
        $db->transBegin();

        try {
            // Failed transaction row (or pending -> failed transition).
            if ($existingTxn === null) {
                $transactionId = $this->transactions->insert(
                    PaymentTransaction::recordFailed(
                        attemptId: (int) $attempt->id,
                        providerTxnId: $event->providerTxnId,
                        providerEventId: $event->providerEventId,
                        orderId: $orderId,
                        amountMinor: $event->amountMinor,
                        currency: $event->currency,
                    ),
                );
            } else {
                TransitionGuard::assert(
                    $existingTxn->statusValue(),
                    PaymentTransactionStatus::FAILED->value,
                    PaymentTransactionStatus::MAP,
                    'payment_transactions#' . (string) $existingTxn->id,
                );

                $this->transactions->markFailed((int) $existingTxn->id);

                $transactionId = (int) $existingTxn->id;
            }

            // Attempt: initiated|redirected -> failed (terminal).
            TransitionGuard::assert(
                $attempt->statusValue(),
                PaymentAttemptStatus::FAILED->value,
                PaymentAttemptStatus::MAP,
                'payment_attempts#' . (string) $attempt->id,
            );

            $this->attempts->updateStatus((int) $attempt->id, PaymentAttemptStatus::FAILED);

            // Order: pending_payment -> payment_failed (the failed attempt
            // ends the order's payment window) — same transaction.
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
                $attempt->attemptRef,
                $attempt->provider,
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
                    'attempt_ref'       => $attempt->attemptRef,
                    'provider_txn_id'   => $event->providerTxnId,
                    'provider_event_id' => $event->providerEventId,
                    'amount_minor'      => $event->amountMinor,
                    'currency'          => $event->currency,
                ],
            );

            $db->transCommit();
        } catch (Throwable $failure) {
            $db->transRollback();

            throw $failure;
        }

        return WebhookOutcome::processed($event->eventKind, $event->orderReference);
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

        // The refund is a SEPARATE movement (PAY-007): own row, own
        // reference; the verified transaction is never rewritten.
        $refund = Refund::request(
            refundRef: 'RF-' . OpaqueId::generate(),
            paymentTransactionId: (int) $transaction->id,
            orderId: $orderId,
            amountMinor: $event->amountMinor,
            currency: $event->currency,
            reason: self::REFUND_REASON,
            actorId: null,
        );

        $db = db_connect();
        $db->transBegin();

        try {
            $refundId = $this->refunds->insert($refund);

            // requested -> processed (provider-confirmed money movement).
            TransitionGuard::assert(
                RefundStatus::REQUESTED->value,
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
                $refund->refundRef,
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
                    'refund_ref'    => $refund->refundRef,
                    'order_id'      => $orderId,
                    'amount_minor'  => $event->amountMinor,
                    'currency'      => $event->currency,
                    'provider_txn_id' => $event->providerTxnId,
                ],
            );

            $db->transCommit();
        } catch (Throwable $failure) {
            $db->transRollback();

            throw $failure;
        }

        return WebhookOutcome::processed($event->eventKind, $event->orderReference);
    }

    // ------------------------------------------------------------------
    // Shared plumbing
    // ------------------------------------------------------------------

    /**
     * markPaid guarded against the snapshot state: an order already past
     * pending_payment (race with a second event or a replay racing the
     * first commit) is logged and skipped — payment-side state still
     * commits.
     */
    private function markOrderPaid(int $orderId, string $providerTxnId): void
    {
        $status = (string) ($this->orderSnapshot->orderWithItems($orderId)?->order['status'] ?? '');

        if ($status !== 'pending_payment') {
            log_message(
                'info',
                '[payment] order #{id} is "{status}" (not pending_payment); markPaid skipped, payment side stands.',
                ['id' => $orderId, 'status' => $status],
            );

            return;
        }

        try {
            $this->orderStatus->markPaid($orderId, $providerTxnId, $this->clock->now());
        } catch (InvalidTransitionException $exception) {
            log_message(
                'info',
                '[payment] order #{id} raced past pending_payment ({msg}); markPaid skipped, payment side stands.',
                ['id' => $orderId, 'msg' => $exception->getMessage()],
            );
        }
    }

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
