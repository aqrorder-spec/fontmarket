<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\Identity\OpaqueId;
use Common\Time\Clock;
use Modules\Payment\Application\Contracts\InitiatePaymentInterface;
use Modules\Payment\Application\DTO\InitiatePaymentRequest;
use Modules\Payment\Application\DTO\PaymentInstruction;
use Modules\Payment\Config\PaymentRules;
use Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayRequest;
use Modules\Payment\Domain\Contracts\PaymentAttemptRepositoryInterface;
use Modules\Payment\Domain\Contracts\PaymentGatewayInterface;
use Modules\Payment\Domain\Entities\PaymentAttempt;
use Modules\Payment\Domain\Events\PaymentInitiated;
use Modules\Payment\Domain\Exceptions\AmountMismatch;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use Modules\Payment\Domain\Exceptions\OrderNotPayable;
use Modules\Order\Application\Contracts\OrderSnapshotQueryInterface;
use Throwable;

/**
 * Payment initiation use case (PAY-001/PAY-002) — implements the frozen
 * cross-module seam InitiatePaymentInterface verbatim.
 *
 * Flow (the Checkout module calls this AFTER placing the order):
 *   1. resolve the committed order snapshot (OrderSnapshotQueryInterface —
 *      PAY-001: amounts are verified against the ORDER, never the client);
 *      missing order / non-pending_payment order -> OrderNotPayable;
 *   2. re-verify request amountMinor+currency against the snapshot totals
 *      -> AmountMismatch on divergence;
 *   3. idempotency: an attempt already exists under this checkout
 *      idempotency key -> return ITS instruction (never a second attempt);
 *   4. provider adapter is injected (Config selection, DEC-006 TBD);
 *   5. createPayment through the gateway (outside any DB transaction);
 *   6. persist the attempt row ('PA-'+OpaqueId, redirect_url, expires_at)
 *      together with the payment.initiated outbox event + audit row inside
 *      ONE database transaction;
 *   7. return the PaymentInstruction for the buyer redirect.
 *
 * @covers PAY-001 PAY-002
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
    ) {
    }

    /**
     * @throws OrderNotPayable     order missing or not in pending_payment
     * @throws AmountMismatch      request amount/currency != order snapshot
     * @throws GatewayUnavailable  adapter failed while opening the session
     */
    public function initiate(InitiatePaymentRequest $request): PaymentInstruction
    {
        // (1) Committed snapshot gate — PAY-001.
        $snapshot = $this->orderSnapshot->orderWithItems($request->orderId);

        if ($snapshot === null) {
            throw OrderNotPayable::forMissingOrder($request->orderId);
        }

        $order = $snapshot->order;

        if ((string) ($order['status'] ?? '') !== self::PAYABLE_ORDER_STATUS) {
            throw OrderNotPayable::forState($request->orderId, (string) ($order['status'] ?? ''));
        }

        // (2) Amount/currency cross-check against the snapshot (PAY-001:
        // the client payload is re-verified, never trusted).
        $expectedMinor = (int) ($order['total_minor'] ?? 0);
        $expectedCurrency = (string) ($order['currency'] ?? '');

        if ($request->amountMinor !== $expectedMinor || $request->currency !== $expectedCurrency) {
            throw AmountMismatch::forOrder(
                ['amount_minor' => $expectedMinor, 'currency' => $expectedCurrency],
                ['amount_minor' => $request->amountMinor, 'currency' => $request->currency],
            );
        }

        // (2b) Marketplace currency allowlist (owner decision 2026-12-22:
        // IDR/USD) — the persisted-order currency is re-asserted before a
        // payment session is opened; legacy/drifted rows fail closed.
        if (! \Common\Money\SupportedCurrencies::isSupported($expectedCurrency)) {
            throw \Modules\Payment\Domain\Exceptions\UnsupportedCurrency::forMarketplace($expectedCurrency);
        }

        // (3) Idempotent replay: same checkout key -> the SAME attempt.
        $existing = $this->attempts->findByIdempotencyKey($request->idempotencyKey);

        if ($existing !== null) {
            if ((int) $existing->orderId !== $request->orderId) {
                throw OrderNotPayable::forIdempotencyConflict($request->orderId, (int) $existing->orderId);
            }

            return $this->instructionFrom($existing);
        }

        // (4) Adapter identity (Config-selected; DEC-006 TBD).
        $provider = $this->gateway->provider();

        // (5) Open the provider session (outside the DB transaction).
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
            throw GatewayUnavailable::forFailure($provider, $failure->getMessage());
        }

        // (6) Persist attempt + event + audit in ONE transaction.
        //     provider_reference stores the gateway's session reference
        //     (session-18): the durable statusFor key the reconciliation
        //     inquires by — no provider redirect-URL parsing on the money
        //     path (PAY-006).
        $attempt = PaymentAttempt::initiate(
            attemptRef: self::REFERENCE_PREFIX . OpaqueId::generate(),
            orderId: $request->orderId,
            provider: $provider,
            amountMinor: $request->amountMinor,
            currency: $request->currency,
            redirectUrl: $result->redirectUrl,
            returnUrl: $request->returnUrl,
            cancelUrl: $request->cancelUrl,
            idempotencyKey: $request->idempotencyKey,
            expiresAt: $this->clock->now()
                ->modify(sprintf('+%d seconds', PaymentRules::ATTEMPT_TTL_SECONDS))
                ->format('Y-m-d H:i:s'),
            providerReference: $result->reference,
        );

        $db = db_connect();
        $db->transBegin();

        try {
            $attemptId = $this->attempts->insert($attempt);

            $this->outbox->append(new PaymentInitiated(
                $request->orderId,
                $attempt->attemptRef,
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
                    'order_id'       => $request->orderId,
                    'attempt_ref'    => $attempt->attemptRef,
                    'provider'       => $provider,
                    'amount_minor'   => $request->amountMinor,
                    'currency'       => $request->currency,
                    'idempotency_key' => $request->idempotencyKey,
                ],
            );

            $db->transCommit();
        } catch (Throwable $failure) {
            $db->transRollback();

            throw $failure;
        }

        // (7) Instruction for the buyer redirect (browser redirect is
        // never proof of payment — PRD §6.6; the return URL is only a
        // landing, verification happens server-side via the webhook).
        return new PaymentInstruction(
            provider: $provider,
            attemptReference: $attempt->attemptRef,
            redirectUrl: $attempt->redirectUrl,
            status: $attempt->statusValue(),
            expiresAt: (string) $attempt->expiresAt,
        );
    }

    /**
     * Replay answer: the instruction of the already-created attempt
     * (status reflects how far it has progressed since).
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
