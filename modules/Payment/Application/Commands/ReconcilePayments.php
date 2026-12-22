<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\State\InvalidTransitionException;
use Common\State\TransitionGuard;
use Common\Time\Clock;
use Modules\Order\Application\Contracts\OrderSnapshotQueryInterface;
use Modules\Order\Application\Contracts\OrderStatusMutationInterface;
use Modules\Payment\Config\PaymentRules;
use Modules\Payment\Domain\Contracts\PaymentAttemptRepositoryInterface;
use Modules\Payment\Domain\Contracts\PaymentGatewayInterface;
use Modules\Payment\Domain\Contracts\PaymentTransactionRepositoryInterface;
use Modules\Payment\Domain\Entities\PaymentAttempt;
use Modules\Payment\Domain\Entities\PaymentTransaction;
use Modules\Payment\Domain\Enums\PaymentAttemptStatus;
use Modules\Payment\Domain\Events\PaymentSucceeded;
use Throwable;

/**
 * Payment reconciliation use case (PAY-006, SHOULD).
 *
 * Scans attempts in a confirmable state (initiated|redirected|succeeded —
 * the spec's "succeeded attempts with no verified transaction" plus the
 * in-flight states a lost webhook leaves behind) older than the
 * reconcile window, asks the provider through the gateway's status
 * inquiry (statusFor by provider reference), and — when the provider
 * answers 'succeeded' with amounts matching the attempt — commits the
 * SAME state a webhook would have: verified transaction row, attempt
 * succeeded, order markPaid, payment.succeeded outbox event, audit row
 * 'payment.reconciled' (invariant 15 posture).
 *
 * Idempotency: attempts whose transaction is already verified are
 * skipped; the webhook idempotency anchor (provider_event_id) is
 * untouched — reconciliation inserts carry the synthetic
 * 'recon-<reference>' marker so a later real webhook for the same
 * payment short-circuits on its own anchor and never double-marks.
 *
 * Provider references (session-18 update): each attempt now carries the
 * DURABLE provider_reference column, populated by InitiatePayment from
 * PaymentGatewayResult->reference (the PayPal Orders-v2 order id with
 * the real adapter; the fake adapter's 'fakesn-' id). The inquiry key
 * is the STORED column; the legacy redirect-URL '?ref=' parse remains
 * only as a fallback for rows written before the column existed
 * (2026-12-22-050000 migration) — the PayPal approve link carries
 * '?token=', never 'ref=', so redirect parsing could not serve the real
 * provider.
 *
 * Intended schedule: hourly (spark payment:reconcile; owner wires
 * app/Config/Tasks.php — deliberately NOT edited by this module).
 *
 * @covers PAY-006
 */
final class ReconcilePayments
{
    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly OrderSnapshotQueryInterface $orderSnapshot,
        private readonly OrderStatusMutationInterface $orderStatus,
        private readonly PaymentAttemptRepositoryInterface $attempts,
        private readonly PaymentTransactionRepositoryInterface $transactions,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return array{scanned: int, synchronized: int, unresolved: int}
     */
    public function reconcile(int $limit = PaymentRules::RECONCILE_BATCH_LIMIT): array
    {
        $cutoff = $this->clock->now()
            ->modify(sprintf('-%d seconds', PaymentRules::RECONCILE_WINDOW_SECONDS))
            ->format('Y-m-d H:i:s');

        $attemptRows = $this->attempts->listReconcilableOlderThan($cutoff, $limit);

        $scanned      = 0;
        $synchronized = 0;
        $unresolved   = 0;

        foreach ($attemptRows as $attempt) {
            $scanned++;

            // Idempotency guard: already verified -> nothing to reconcile.
            if ($this->transactions->findVerifiedForAttempt((int) $attempt->id) !== null) {
                $unresolved++;

                continue;
            }

            // Inquiry key: the STORED provider reference (session-18)
            // when present; LEGACY fallback parses the fake adapter's
            // '?ref=' redirect URL for rows written before the column
            // existed (a real-provider link like PayPal's '?token=' was
            // never parseable here — the reason the column exists).
            $reference = $attempt->providerReference
                ?? self::providerReferenceFromRedirectUrl($attempt->redirectUrl);

            if ($reference === null) {
                $this->note($attempt, 'no-provider-reference');
                $unresolved++;

                continue;
            }

            try {
                $status = $this->gateway->statusFor($reference);
            } catch (Throwable $failure) {
                log_message(
                    'error',
                    '[payment] reconciliation status inquiry failed for attempt {ref}: {msg}',
                    ['ref' => $attempt->attemptRef, 'msg' => $failure->getMessage()],
                );
                $this->note($attempt, 'inquiry-failed');
                $unresolved++;

                continue;
            }

            if ($status === null) {
                $this->note($attempt, 'provider-unknown');
                $unresolved++;

                continue;
            }

            if ($status->status !== 'succeeded') {
                $this->note($attempt, 'provider-reported-' . $status->status);
                $unresolved++;

                continue;
            }

            // Amount/currency cross-check before trusting the report.
            if ($status->amountMinor !== $attempt->amountMinor || $status->currency !== $attempt->currency) {
                log_message(
                    'error',
                    '[payment] reconciliation amount mismatch for attempt {ref} (expected {cur} {expected}, provider reported {rcur} {reported}); skipped.',
                    [
                        'ref'      => $attempt->attemptRef,
                        'cur'      => $attempt->currency,
                        'expected' => $attempt->amountMinor,
                        'rcur'     => $status->currency,
                        'reported' => $status->amountMinor,
                    ],
                );
                $this->note($attempt, 'amount-mismatch');
                $unresolved++;

                continue;
            }

            $this->synchronize($attempt, $reference, $status->providerTxnId);
            $synchronized++;
        }

        return ['scanned' => $scanned, 'synchronized' => $synchronized, 'unresolved' => $unresolved];
    }

    // ------------------------------------------------------------------
    // Synchronization (the webhook-equivalent state commit)
    // ------------------------------------------------------------------

    private function synchronize(PaymentAttempt $attempt, string $reference, string $providerTxnId): void
    {
        $orderId = (int) $attempt->orderId;

        $db = db_connect();
        $db->transBegin();

        try {
            $transactionId = $this->transactions->insert(
                PaymentTransaction::recordVerified(
                    attemptId: (int) $attempt->id,
                    providerTxnId: $providerTxnId,
                    providerEventId: 'recon-' . $reference,
                    orderId: $orderId,
                    amountMinor: $attempt->amountMinor,
                    currency: $attempt->currency,
                    verifiedAt: $this->clock->nowString(),
                ),
            );

            if ($attempt->status !== PaymentAttemptStatus::SUCCEEDED) {
                TransitionGuard::assert(
                    $attempt->statusValue(),
                    PaymentAttemptStatus::SUCCEEDED->value,
                    PaymentAttemptStatus::MAP,
                    'payment_attempts#' . (string) $attempt->id,
                );

                $this->attempts->updateStatus((int) $attempt->id, PaymentAttemptStatus::SUCCEEDED);
            }

            // Order side: markPaid only while pending_payment (races with a
            // late real webhook are logged and skipped — idempotent).
            $orderStatus = (string) ($this->orderSnapshot->orderWithItems($orderId)?->order['status'] ?? '');

            if ($orderStatus === 'pending_payment') {
                try {
                    $this->orderStatus->markPaid($orderId, $providerTxnId, $this->clock->now());
                } catch (InvalidTransitionException $exception) {
                    log_message(
                        'info',
                        '[payment] order #{id} raced past pending_payment during reconciliation ({msg}); payment side stands.',
                        ['id' => $orderId, 'msg' => $exception->getMessage()],
                    );
                }
            }

            $this->outbox->append(new PaymentSucceeded(
                $orderId,
                $attempt->attemptRef,
                $attempt->provider,
                $attempt->amountMinor,
                $attempt->currency,
                $this->clock->now(),
            ));

            $this->audit->record(
                'payment.reconciled',
                'payment_transaction',
                $transactionId,
                [
                    'order_id'        => $orderId,
                    'attempt_ref'     => $attempt->attemptRef,
                    'provider_txn_id' => $providerTxnId,
                    'amount_minor'    => $attempt->amountMinor,
                    'currency'        => $attempt->currency,
                    'source'          => 'status-inquiry',
                ],
            );

            $db->transCommit();
        } catch (Throwable $failure) {
            $db->transRollback();

            log_message(
                'error',
                '[payment] reconciliation synchronization failed for attempt {ref}: {msg}',
                ['ref' => $attempt->attemptRef, 'msg' => $failure->getMessage()],
            );
        }
    }

    // ------------------------------------------------------------------
    // Shared plumbing
    // ------------------------------------------------------------------

    /**
     * Audit-only note for examined-but-unresolved attempts (PAY-006:
     * the reconciliation process itself is observable).
     */
    private function note(PaymentAttempt $attempt, string $outcome): void
    {
        $this->audit->record(
            'payment.reconciled',
            'payment_attempt',
            $attempt->id,
            [
                'order_id'    => (int) $attempt->orderId,
                'attempt_ref' => $attempt->attemptRef,
                'provider'    => $attempt->provider,
                'outcome'     => $outcome,
            ],
        );
    }

    /**
     * LEGACY fallback: recover the provider reference from the FAKE
     * adapter's redirect URL '?ref=' query parameter — used only for
     * attempt rows written before the provider_reference column existed
     * (2026-12-22-050000). Real-provider approve links (e.g. PayPal's
     * '?token=') are served by the stored column, never this parse.
     */
    private static function providerReferenceFromRedirectUrl(?string $redirectUrl): ?string
    {
        if ($redirectUrl === null || $redirectUrl === '') {
            return null;
        }

        $query = parse_url($redirectUrl, PHP_URL_QUERY);

        if (! is_string($query) || $query === '') {
            return null;
        }

        $params = [];
        parse_str($query, $params);

        $reference = isset($params['ref']) ? (string) $params['ref'] : '';

        return $reference === '' ? null : $reference;
    }
}
