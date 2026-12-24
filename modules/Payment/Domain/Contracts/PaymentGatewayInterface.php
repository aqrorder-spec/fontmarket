<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Contracts;

use Modules\Payment\Domain\Contracts\Gateway\IncomingWebhook;
use Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayRequest;
use Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayResult;
use Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayStatus;
use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayRequest;
use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResource;
use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResult;
use Modules\Payment\Domain\Contracts\Gateway\VerifiedPaymentEvent;
use Modules\Payment\Domain\Exceptions\WebhookSignatureInvalid;

/**
 * Provider gateway contract (PAY-002; PRD §12.2 conceptual contract,
 * adapted; ADR-0006: interface-first, provider choice TBD — DEC-006).
 *
 * The Order domain NEVER depends on a provider SDK; every provider
 * concern (redirect creation, webhook verification, refunds, status
 * inquiry) is expressed through this seam and implemented by adapters
 * (FakePaymentGateway default; Midtrans/Xendit adapters are
 * config-selectable once DEC-006 is ratified — do NOT invent the
 * provider choice here).
 *
 * The signature set mirrors PRD §12.2 with two mechanical adaptations:
 *   - getTransaction(providerReference) -> statusFor(providerReference): ?PaymentGatewayStatus
 *     (nullable: the provider may not know the reference — lost webhooks
 *     reconciliation reads null as "no information");
 *   - provider(): string added so webhook routing and adapter selection
 *     can verify the adapter identity without service-locator lookups.
 *
 * Method shapes are deliberately small DTO/VO records (Gateway\
 * namespace) so adapters never exchange provider-native objects across
 * the seam. PRD §12.2 note applies verbatim: final methods follow the
 * provider's actual capabilities — an adapter that cannot refund or
 * cannot answer status inquiries throws GatewayUnavailable instead of
 * faking a result.
 *
 * @covers PAY-002 PAY-003 PAY-006 PAY-007
 */
interface PaymentGatewayInterface
{
    /** Adapter identity ('fake' default; DEC-006 TBD for real providers). */
    public function provider(): string;

    /**
     * Open a provider payment session for the order (PAY-002).
     *
     * @throws \Modules\Payment\Domain\Exceptions\GatewayUnavailable adapter/transport failure
     */
    public function createPayment(PaymentGatewayRequest $request): PaymentGatewayResult;

    /**
     * Capture an APPROVED provider payment session server-side (PAY-005,
     * wave 4; Orders-v2 flow: the merchant backend moves the money by
     * POSTing the capture after the buyer approves — the redirect alone
     * never completes the payment).
     *
     * The idempotency key MUST be stable across retries of the SAME
     * attempt (provider-side request deduplication); an adapter that
     * cannot capture (a provider that auto-captures on approval) throws
     * GatewayUnavailable instead of faking a result — same "final
     * methods follow provider capabilities" rule as refunds.
     *
     * @throws \Modules\Payment\Domain\Exceptions\GatewayUnavailable adapter/transport failure,
     *         or the provider refuses the capture (e.g. order not approved yet)
     */
    public function capture(string $providerReference, string $idempotencyKey): PaymentGatewayStatus;

    /**
     * Verify a provider webhook: signature first (PAY-003), then parse
     * and REDACT the payload (PAY-005 — the returned VerifiedPaymentEvent
     * carries a whitelist-rebuilt payload, never the raw echo).
     *
     * @throws WebhookSignatureInvalid signature missing/mismatched, payload malformed
     */
    public function verifyWebhook(IncomingWebhook $webhook): VerifiedPaymentEvent;

    /**
     * Request a refund of a provider transaction (PAY-007).
     *
     * P1-RF-02 (financial P1 follow-up, Batch B): the request carries the
     * refund OPERATION identity — the adapter MUST send the operation's
     * providerRequestId as the provider idempotency key (PayPal:
     * PayPal-Request-Id) and the refundRef in the provider's documented
     * correlation field (PayPal: custom_id). Two distinct operations for
     * the same capture and amount must NEVER share one provider key.
     *
     * @throws \Modules\Payment\Domain\Exceptions\GatewayUnavailable adapter/transport failure
     */
    public function refund(RefundGatewayRequest $request): RefundGatewayResult;

    /**
     * Provider refund RESOURCE lookup by the provider refund movement id
     * (P1-RF-02): PayPal GET /v2/payments/refunds/{refundId}. Resolves the
     * movement's custom_id (our marketplace refundRef when the refund was
     * ours) and the ORIGINAL capture — the exact-correlation fallback when
     * a refund webhook omits the custom reference; also the
     * post-retention-window reconciliation posture (the operation key's
     * provider dedup is finite — after it lapses, movement lookup by
     * refund id replaces key replay). Null when the provider reports no
     * such movement.
     *
     * @throws \Modules\Payment\Domain\Exceptions\GatewayUnavailable adapter/transport failure
     */
    public function refundResource(string $providerRefundId): ?RefundGatewayResource;

    /**
     * Status inquiry by provider reference (PAY-006 reconciliation);
     * null when the provider reports no such reference.
     */
    public function statusFor(string $providerReference): ?PaymentGatewayStatus;
}
