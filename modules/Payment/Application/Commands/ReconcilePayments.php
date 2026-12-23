<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Commands;

use Modules\Payment\Application\DTO\ReconciliationResult;
use Modules\Payment\Application\DTO\SettlementStatus;
use Modules\Payment\Application\Exceptions\SettlementFailure;
use Modules\Payment\Config\PaymentRules;
use Modules\Payment\Domain\Contracts\PaymentAttemptRepositoryInterface;
use Modules\Payment\Domain\Contracts\PaymentGatewayInterface;
use Modules\Payment\Domain\Contracts\PaymentTransactionRepositoryInterface;
use Common\Contracts\AuditWriterInterface;
use Common\Time\Clock;
use Throwable;

/**
 * Payment reconciliation use case (PAY-006, SHOULD).
 *
 * Scans attempts in a confirmable state (initiated|redirected|succeeded —
 * the spec's "succeeded attempts with no verified transaction" plus the
 * in-flight states a lost webhook leaves behind) older than the
 * reconcile window, asks the provider through the gateway's status
 * inquiry (statusFor by provider reference), and — when the provider
 * answers 'succeeded' with amounts matching the attempt — routes the
 * settlement through the SHARED serialization protocol
 * (SettlePaymentSucceeded: attempt-row lock + canonical re-read + the
 * webhook-equivalent commit: verified transaction row, attempt succeeded,
 * order markPaid, payment.succeeded outbox event, 'payment.reconciled'
 * audit row — invariant 15 posture).
 *
 * Session-19 (F-09) outcome semantics: reconcile() returns a
 * ReconciliationResult whose `committed` counter is incremented ONLY for
 * settlements the protocol CONFIRMED committed; rolled-back, refused and
 * ambiguous commits count as `failed` (never as synchronized); attempts
 * found already verified count as `alreadySettled`. A failure is never
 * swallowed into a success count.
 *
 * Idempotency: attempts whose transaction is already verified are
 * skipped; the webhook idempotency anchor (provider_event_id) is
 * untouched — reconciliation inserts carry the synthetic
 * 'recon-<reference>' marker so a later real webhook for the same
 * payment short-circuits on its own anchor and never double-marks.
 *
 * Provider references (session-18): the inquiry key is the STORED
 * provider_reference column (InitiatePayment persists
 * PaymentGatewayResult->reference); the legacy redirect-URL '?ref=' parse
 * remains only as a fallback for rows written before the column existed
 * (2026-12-22-050000 migration).
 *
 * Intended schedule: hourly (spark payment:reconcile; owner wires
 * app/Config/Tasks.php). Overlapping runs are safe: the second run
 * serializes on the attempt-row lock and resolves already-settled.
 *
 * @covers PAY-006
 */
final class ReconcilePayments
{
    public function __construct(
        private readonly PaymentGatewayInterface $gateway,
        private readonly SettlePaymentSucceeded $settlement,
        private readonly PaymentAttemptRepositoryInterface $attempts,
        private readonly PaymentTransactionRepositoryInterface $transactions,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Outcome semantics (session-19, F-09): committed counts only
     * confirmed commits; failed carries every non-confirmed settlement.
     */
    public function reconcile(int $limit = PaymentRules::RECONCILE_BATCH_LIMIT): ReconciliationResult
    {
        $cutoff = $this->clock->now()
            ->modify(sprintf('-%d seconds', PaymentRules::RECONCILE_WINDOW_SECONDS))
            ->format('Y-m-d H:i:s');

        $attemptRows = $this->attempts->listReconcilableOlderThan($cutoff, $limit);

        $scanned        = 0;
        $committed      = 0;
        $alreadySettled = 0;
        $unresolved     = 0;
        $failed         = 0;
        $recovered      = 0;

        foreach ($attemptRows as $attempt) {
            $scanned++;

            // Cheap idempotency pre-check OUTSIDE the lock: most
            // already-settled attempts never reach a provider inquiry.
            // (The locked re-read inside the settlement is the
            // race-proof authority.)
            if ($this->transactions->findVerifiedForAttempt((int) $attempt->id) !== null) {
                $alreadySettled++;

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

            // Settlement through the shared serialization protocol: the
            // attempt-row lock + canonical re-read + webhook-equivalent
            // commit, or a typed failure — never a swallowed one.
            try {
                $result = $this->settlement->settle(
                    attemptId: (int) $attempt->id,
                    providerTxnId: $status->providerTxnId,
                    providerEventId: 'recon-' . $reference,
                    auditAction: 'payment.reconciled',
                    auditContext: [
                        'provider_txn_id' => $status->providerTxnId,
                        'source'           => 'status-inquiry',
                    ],
                );
            } catch (SettlementFailure $failure) {
                log_message(
                    'error',
                    '[payment] reconciliation synchronization failed for attempt {ref}: {msg}',
                    ['ref' => $attempt->attemptRef, 'msg' => $failure->getMessage()],
                );
                $this->note($attempt, 'synchronization-failed');
                $failed++;

                continue;
            }

            if ($result->status === SettlementStatus::ALREADY_SETTLED) {
                // Raced a webhook/worker between the pre-check and the
                // lock: the settlement exists — not re-asked, not
                // re-counted as committed by THIS run.
                $alreadySettled++;

                continue;
            }

            if ($result->status === SettlementStatus::LATE_RECOVERY) {
                // F-02: the provider captured against an ineligible
                // (expired) order — the durable recovery case committed;
                // NEVER counted as a normal synchronized settlement.
                $recovered++;

                continue;
            }

            $committed++;
        }

        return new ReconciliationResult($scanned, $committed, $alreadySettled, $unresolved, $failed, $recovered);
    }

    // ------------------------------------------------------------------
    // Shared plumbing
    // ------------------------------------------------------------------

    /**
     * Audit-only note for examined-but-unsettled attempts (PAY-006:
     * the reconciliation process itself is observable). An audit
     * infrastructure failure here must never abort the scan — log it and
     * carry on (the failure is already counted; no success effect ever
     * depends on this note).
     */
    private function note(\Modules\Payment\Domain\Entities\PaymentAttempt $attempt, string $outcome): void
    {
        try {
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
        } catch (Throwable $auditFailure) {
            log_message(
                'error',
                '[payment] reconciliation outcome note could not be recorded for attempt {ref}: {msg}',
                ['ref' => $attempt->attemptRef, 'msg' => $auditFailure->getMessage()],
            );
        }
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
