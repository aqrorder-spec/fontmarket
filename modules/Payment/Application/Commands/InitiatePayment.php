<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\Identity\OpaqueId;
use Common\Time\Clock;
use Common\Tx\AtomicTransaction;
use Common\Tx\TransactionFailure;
use Modules\Payment\Application\Contracts\InitiatePaymentInterface;
use Modules\Payment\Application\DTO\InitiatePaymentRequest;
use Modules\Payment\Application\DTO\PaymentInstruction;
use Modules\Payment\Config\PaymentRules;
use Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayRequest;
use Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayResult;
use Modules\Payment\Domain\Contracts\PaymentAttemptRepositoryInterface;
use Modules\Payment\Domain\Contracts\PaymentGatewayInterface;
use Modules\Payment\Domain\Entities\PaymentAttempt;
use Modules\Payment\Domain\Events\PaymentInitiated;
use Modules\Payment\Domain\Exceptions\AmountMismatch;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use Modules\Payment\Domain\Exceptions\OrderNotPayable;
use Modules\Payment\Domain\Exceptions\PaymentInitiationAmbiguous;
use Modules\Order\Application\Contracts\OrderSnapshotQueryInterface;
use CodeIgniter\Database\BaseConnection;
use Throwable;

/**
 * Payment initiation use case (PAY-001/PAY-002) — implements the frozen
 * cross-module seam InitiatePaymentInterface verbatim.
 *
 * Flow (the Checkout module calls this AFTER placing the order) — the
 * F-01 two-phase shape (financial P0 wave):
 *
 *   0. resolve the committed order snapshot (OrderSnapshotQueryInterface
 *      — PAY-001: amounts are verified against the ORDER, never the
 *      client) + amount/currency re-check + idempotent replay answer;
 *   1. PHASE A (AtomicTransaction): the durable intent row — the payment
 *      attempt is committed BEFORE the provider call (status 'initiated',
 *      provider_reference/redirect_url NULL, real idempotency key). This
 *      row is the local anchor that (a) a webhook arriving during or
 *      after an ambiguous initiation resolves against and (b) recovery
 *      re-reads by key; audit action 'payment.initiation_opened';
 *   2. the provider createPayment call — OUTSIDE every transaction (no
 *      database lock is ever held over provider I/O);
 *   3. PHASE B (AtomicTransaction): lockForUpdate re-read + the CONDITIONAL
 *      session record (recordSession: UPDATE only while provider_reference
 *      IS NULL; the single winner returns affectedRows === 1) + the
 *      payment.initiated outbox event + audit row — all inside the ONE
 *      transaction; a losing re-run re-reads the winner's row;
 *   4. the instruction for the buyer redirect.
 *
 * Failure contract (F-01): no code path returns a normal initiated-payment
 * result before a CONFIRMED durable local commit. Phase/commit failures
 * surface typed through AtomicTransaction; a phase-B failure triggers the
 * recovery re-read (commit landed → the instruction is returned; not
 * landed → phase B re-runs ONCE) and a second failure throws the typed
 * PaymentInitiationAmbiguous — the provider payment stays recoverable by
 * retrying the SAME key (adapter idempotency dedup) or reconciliation.
 *
 * @covers PAY-001 PAY-002 F-01
 */
final class InitiatePayment implements InitiatePaymentInterface
{
    /** The only order state an attempt may be opened against (PRD §6.6). */
    private const PAYABLE_ORDER_STATUS = 'pending_payment';

    /** Public attempt reference prefix (mirror of PaymentAttempt::REFERENCE_PREFIX). */
    private const REFERENCE_PREFIX = 'PA-';

    public function __construct(
        private readonly OrderSnapshotQueryInterface $orderSnapshot,
        private readonly PaymentGatewayInterface $gateway,
        private readonly PaymentAttemptRepositoryInterface $attempts,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
        /**
         * Shared CI4 connection for the three AtomicTransaction boundaries
         * (null = db_connect(), the production posture — every repository
         * write joins the SAME shared connection, so the boundaries are
         * real). Unit lanes may hand a scriptable connection double to
         * prove the typed begin/commit failure arms (the
         * AtomicTransactionTest StubConnection pattern).
         */
        private readonly ?BaseConnection $connection = null,
    ) {
    }

    /**
     * @throws OrderNotPayable              order missing or not in pending_payment
     * @throws AmountMismatch                request amount/currency != order snapshot
     * @throws GatewayUnavailable            adapter failed while opening the session
     * @throws TransactionFailure            a local transaction could not be opened or committed
     * @throws PaymentInitiationAmbiguous    provider session created, local commit unconfirmed
     */
    public function initiate(InitiatePaymentRequest $request): PaymentInstruction
    {
        // (0) Committed snapshot gate — PAY-001.
        $snapshot = $this->orderSnapshot->orderWithItems($request->orderId);

        if ($snapshot === null) {
            throw OrderNotPayable::forMissingOrder($request->orderId);
        }

        $order = $snapshot->order;

        if ((string) ($order['status'] ?? '') !== self::PAYABLE_ORDER_STATUS) {
            throw OrderNotPayable::forState($request->orderId, (string) ($order['status'] ?? ''));
        }

        // (0b) Amount/currency cross-check against the snapshot (PAY-001:
        // the client payload is re-verified, never trusted).
        $expectedMinor = (int) ($order['total_minor'] ?? 0);
        $expectedCurrency = (string) ($order['currency'] ?? '');

        if ($request->amountMinor !== $expectedMinor || $request->currency !== $expectedCurrency) {
            throw AmountMismatch::forOrder(
                ['amount_minor' => $expectedMinor, 'currency' => $expectedCurrency],
                ['amount_minor' => $request->amountMinor, 'currency' => $request->currency],
            );
        }

        // (0c) Marketplace currency allowlist (owner decision 2026-12-22:
        // IDR/USD) — the persisted-order currency is re-asserted before a
        // payment session is opened; legacy/drifted rows fail closed.
        if (! \Common\Money\SupportedCurrencies::isSupported($expectedCurrency)) {
            throw \Modules\Payment\Domain\Exceptions\UnsupportedCurrency::forMarketplace($expectedCurrency);
        }

        // (0d) Idempotent replay: same checkout key -> the SAME attempt.
        $existing = $this->attempts->findByIdempotencyKey($request->idempotencyKey);

        if ($existing !== null) {
            if ((int) $existing->orderId !== $request->orderId) {
                throw OrderNotPayable::forIdempotencyConflict($request->orderId, (int) $existing->orderId);
            }

            if ($existing->providerReference === null) {
                // F-01 re-open: a phase-A-only intent row (the provider call
                // previously failed or its phase B could not be confirmed).
                // The provider dedups the session by the SAME key, so the
                // re-open lands on the same logical payment — one attempt
                // row + one provider payment per key, ever.
                return $this->openAndRecordSession((int) $existing->id, $request);
            }

            return $this->instructionFrom($existing);
        }

        // (1) PHASE A — the durable intent row, committed BEFORE the
        // provider call. AtomicTransaction: a refused begin/status/commit
        // surfaces typed and NOTHING is reported as initiated.
        $attempt = PaymentAttempt::initiate(
            attemptRef: self::REFERENCE_PREFIX . OpaqueId::generate(),
            orderId: $request->orderId,
            provider: $this->gateway->provider(),
            amountMinor: $request->amountMinor,
            currency: $request->currency,
            redirectUrl: null,
            returnUrl: $request->returnUrl,
            cancelUrl: $request->cancelUrl,
            idempotencyKey: $request->idempotencyKey,
            expiresAt: $this->freshExpiry(),
            providerReference: null,
        );

        $attemptId = AtomicTransaction::run(
            'payment.initiate.phase-a order#' . $request->orderId,
            function () use ($attempt, $request): int {
                $id = $this->attempts->insert($attempt);

                $this->audit->record(
                    'payment.initiation_opened',
                    'payment_attempt',
                    $id,
                    [
                        'order_id'        => $request->orderId,
                        'attempt_ref'     => $attempt->attemptRef,
                        'idempotency_key' => $request->idempotencyKey,
                    ],
                );

                return $id;
            },
            $this->connection,
        );

        // (2) Provider session — outside every transaction (no lock is
        // held over provider I/O; the durable intent row above is the
        // bridge across the DB/provider boundary).
        return $this->openAndRecordSession($attemptId, $request);
    }

    /**
     * Steps (2)+(3): call the provider, then record the session through
     * the CONDITIONAL single-writer write + outbox/audit inside ONE
     * transaction. Called for a fresh phase-A intent row (new initiation)
     * and for a replayed phase-A-only row (F-01 re-open).
     */
    private function openAndRecordSession(int $attemptId, InitiatePaymentRequest $request): PaymentInstruction
    {
        $provider = $this->gateway->provider();

        try {
            $result = $this->gateway->createPayment(new PaymentGatewayRequest(
                orderId: $request->orderId,
                orderNumber: $request->orderNumber,
                amountMinor: $request->amountMinor,
                currency: $request->currency,
                returnUrl: $request->returnUrl,
                cancelUrl: $request->cancelUrl,
                idempotencyKey: $request->idempotencyKey,
            ));
        } catch (Throwable $failure) {
            // Definite provider failure: no provider payment exists. The
            // durable intent row stays (initiated, reference NULL) — the
            // visible operational record; a retry of the same key re-opens
            // through this same path (never a second row, never a second
            // provider payment once the adapter lands).
            $this->recordInitiationFailure($attemptId, $request, $failure->getMessage());

            throw GatewayUnavailable::forFailure($provider, $failure->getMessage());
        }

        // (3) PHASE B — the session record + outbox + audit in ONE
        // transaction, single-writer conditional.
        try {
            return $this->recordSessionAndInstruction($attemptId, $request, $result, $provider);
        } catch (TransactionFailure $phase) {
            // F-01 recovery: re-read by the stable idempotency key — a
            // commit that landed after all answers with the recorded row;
            // a commit that did NOT land gets ONE re-run; a second
            // failure is the typed ambiguous outcome (visible, never a
            // silent success).
            $landed = $this->attempts->findByIdempotencyKey($request->idempotencyKey);

            if ($landed !== null && $landed->providerReference === $result->reference) {
                log_message(
                    'info',
                    '[payment] initiation phase B for order #{id} recovered by re-read (key "{key}", reference "{ref}").',
                    ['id' => $request->orderId, 'key' => $request->idempotencyKey, 'ref' => $result->reference],
                );

                return $this->instructionFrom($landed);
            }

            try {
                return $this->recordSessionAndInstruction($attemptId, $request, $result, $provider);
            } catch (TransactionFailure $second) {
                throw PaymentInitiationAmbiguous::forUnconfirmedCommit(
                    $request->orderId,
                    $request->idempotencyKey,
                    $result->reference,
                    $second->getMessage(),
                );
            }
        }
    }

    /**
     * Phase B proper: lockForUpdate re-read, conditional recordSession
     * (only the winner appends the outbox event + audit row), commit
     * through AtomicTransaction, then the instruction off the recorded
     * row.
     */
    private function recordSessionAndInstruction(
        int $attemptId,
        InitiatePaymentRequest $request,
        PaymentGatewayResult $result,
        string $provider,
    ): PaymentInstruction {
        $attempt = AtomicTransaction::run(
            'payment.initiate.phase-b order#' . $request->orderId,
            function () use ($attemptId, $request, $result, $provider): PaymentAttempt {
                $locked = $this->attempts->lockForUpdate($attemptId);

                if ($locked === null || (int) $locked->orderId !== $request->orderId) {
                    throw GatewayUnavailable::forFailure($provider, 'the initiation intent row vanished mid-flight');
                }

                $recorded = $this->attempts->recordSession(
                    $attemptId,
                    $result->reference,
                    $result->redirectUrl,
                    $this->freshExpiry(),
                );

                if ($recorded) {
                    // Single winner: the payment.initiated event + audit
                    // row ride in the SAME transaction as the session
                    // record. A losing re-run re-reads the winner's row and
                    // appends NOTHING (no duplicate event, ever).
                    $this->outbox->append(new PaymentInitiated(
                        $request->orderId,
                        $locked->attemptRef,
                        $provider,
                        $request->amountMinor,
                        $request->currency,
                        $this->clock->now(),
                    ));

                    $this->audit->record(
                        'payment.initiated',
                        'payment_attempt',
                        $attemptId,
                        [
                            'order_id'        => $request->orderId,
                            'attempt_ref'     => $locked->attemptRef,
                            'provider'        => $provider,
                            'amount_minor'    => $request->amountMinor,
                            'currency'        => $request->currency,
                            'idempotency_key' => $request->idempotencyKey,
                        ],
                    );
                }

                return $this->attempts->find($attemptId) ?? $locked;
            },
            $this->connection,
        );

        return $this->instructionFrom($attempt);
    }

    /**
     * Durable record that the provider refused/unreachable the open —
     * the intent row's own audit trail (the row itself stays 'initiated'
     * + NULL reference: visible to ops, reconcilable, retryable by key).
     */
    private function recordInitiationFailure(int $attemptId, InitiatePaymentRequest $request, string $reason): void
    {
        try {
            AtomicTransaction::run(
                'payment.initiate.failed order#' . $request->orderId,
                function () use ($attemptId, $request, $reason): void {
                    $this->audit->record(
                        'payment.initiation_failed',
                        'payment_attempt',
                        $attemptId,
                        [
                            'order_id'        => $request->orderId,
                            'idempotency_key' => $request->idempotencyKey,
                            'reason'          => $reason,
                        ],
                    );
                },
                $this->connection,
            );
        } catch (TransactionFailure $auditFailure) {
            // The provider failure is the caller's answer; the audit
            // trail write is best-effort observable (logged) and never
            // masks the GatewayUnavailable.
            log_message(
                'error',
                '[payment] initiation-failure audit for order #{id} could not be written: {msg}',
                ['id' => $request->orderId, 'msg' => $auditFailure->getMessage()],
            );
        }
    }

    /** Attempt-window expiry from the rules TTL (immutable at intent time). */
    private function freshExpiry(): string
    {
        return $this->clock->now()
            ->modify(sprintf('+%d seconds', PaymentRules::ATTEMPT_TTL_SECONDS))
            ->format('Y-m-d H:i:s');
    }

    /**
     * Replay answer: the instruction of the recorded attempt (status
     * reflects how far it has progressed since).
     */
    private function instructionFrom(PaymentAttempt $attempt): PaymentInstruction
    {
        return new PaymentInstruction(
            provider: $attempt->provider,
            attemptReference: $attempt->attemptRef,
            redirectUrl: $attempt->redirectUrl,
            status: $attempt->statusValue(),
            expiresAt: (string) $attempt->expiresAt,
        );
    }
}
