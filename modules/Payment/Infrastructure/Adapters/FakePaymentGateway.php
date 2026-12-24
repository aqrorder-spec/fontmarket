<?php

declare(strict_types=1);

namespace Modules\Payment\Infrastructure\Adapters;

use Common\Identity\OpaqueId;
use Modules\Payment\Config\PaymentRules;
use Modules\Payment\Domain\Contracts\Gateway\IncomingWebhook;
use Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayRequest;
use Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayResult;
use Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayStatus;
use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayRequest;
use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResource;
use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResult;
use Modules\Payment\Domain\Contracts\Gateway\VerifiedPaymentEvent;
use Modules\Payment\Domain\Contracts\PaymentGatewayInterface;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use Modules\Payment\Domain\Exceptions\WebhookSignatureInvalid;

/**
 * Deterministic fake payment gateway (PAY-002; ADR-0006: interface-first,
 * provider TBD DEC-006 — the DEFAULT adapter until a real provider is
 * ratified; Midtrans/Xendit adapters are config-selectable later via
 * payment.provider).
 *
 * createPayment: opens a sandbox session and redirects to the LOCAL
 * hosted-page stand-in (/webhooks/fake/pay-sandbox?ref=...) — the
 * "provider page" of this fake posture.
 *
 * verifyWebhook (PAY-003): HMAC-SHA256 of the raw body with the secret
 * from env payment.fakeWebhookSecret (default 'dev-secret', TBD —
 * never logged, never echoed) compared through hash_equals; the
 * expected signature rides the X-Fake-Signature header. The verified
 * event's payload is REDACTED (whitelist-rebuilt) — never the raw body.
 *
 * P1-RF-02 (financial P1 follow-up, Batch B): the fake enforces the
 * operation-identity refund contract like the real adapter does —
 *
 *   refund() journals every request (refundRef + providerRequestId)
 *   and DEDUPS by providerRequestId (the same operation key replays
 *   the SAME provider movement id — one movement per operation, ever);
 *   two distinct operations never share a movement;
 *
 *   verifyWebhook() maps refund events with the identity split:
 *   transaction_id = the refund MOVEMENT id, optional refund_ref =
 *   custom_id (the marketplace refundRef; missing = no correlation),
 *   optional capture_id = the original capture;
 *
 *   refundResource() answers from the journal (movement -> the
 *   operation's refundRef + custom correlation) — the exact lookup
 *   lane the refund webhook path uses when custom_id is absent.
 *
 * SANDBOX/NEEDS_REVIEW notes:
 *   - session state is in-memory (per-process): fine for tests and the
 *     local sandbox page; a real provider holds the session itself;
 *   - webhook body schema is the fake's own documented contract:
 *     {event_id, transaction_id, event_kind, order_reference,
 *      amount_minor, currency} (snake_case) + the refund-identity
 *     extensions {refund_ref?, capture_id?} for refund events;
 *   - statusFor answers 'succeeded' for known references only.
 *
 * @covers PAY-002 PAY-003 PAY-006 PAY-007 P1-RF-02
 */
final class FakePaymentGateway implements PaymentGatewayInterface
{
    public const PROVIDER_ID = 'fake';

    public const SIGNATURE_HEADER = 'X-Fake-Signature';

    /** Whitelist of webhook body keys the PAY-005 record may store. */
    private const PAYLOAD_KEYS = [
        'event_id', 'transaction_id', 'event_kind',
        'order_reference', 'amount_minor', 'currency',
        'refund_ref', 'capture_id',
    ];

    /** Required webhook body keys (all must be present and non-empty). */
    private const REQUIRED_KEYS = [
        'event_id', 'transaction_id', 'event_kind',
        'order_reference', 'amount_minor', 'currency',
    ];

    /**
     * @var array<string, PaymentGatewayRequest> provider session reference => request
     */
    private array $sessions = [];

    /**
     * F-01 idempotency-key dedup map (mirror of PayPal's PayPal-Request-Id
     * dedup on order creation): idempotency key => the session reference
     * that key already opened. A retry of the SAME initiation operation
     * must reuse the provider's session, never mint a second provider
     * payment — the fake (the default adapter posture) now enforces the
     * same contract the real adapter carries.
     *
     * @var array<string, string> idempotency key => session reference
     */
    private array $sessionByKey = [];

    /**
     * P1-RF-02: refund-operation journal — every refund() call in order
     * (refund_ref, provider_request_id, amount_minor, currency). Tests
     * assert the operation identity the command actually carried.
     *
     * @var list<array<string, int|string>>
     */
    public array $refundCalls = [];

    /** P1-RF-02: refund dedup — provider movement id per providerRequestId. @var array<string, string> */
    private array $refundMovementByKey = [];

    /** P1-RF-02: refund-resource script (movement id => scripted answer). @var array<string, ?RefundGatewayResource> */
    public array $scriptedRefundResources = [];

    /** P1-RF-02: scripted lookup failure for the redelivery posture. */
    public bool $failNextRefundResource = false;

    /** P1-RF-02 follow-up (retry & recovery): scripted refund POST answer — the exact RefundGatewayResult a retry settles through (null = the default COMPLETED posture). */
    public ?RefundGatewayResult $scriptedRefundResult = null;

    /** P1-RF-02 follow-up (retry & recovery): scripted refund POST transport failure (the ambiguous timeout posture). */
    public bool $failNextRefund = false;

    public function provider(): string
    {
        return self::PROVIDER_ID;
    }

    public function createPayment(PaymentGatewayRequest $request): PaymentGatewayResult
    {
        $existing = $this->sessionByKey[$request->idempotencyKey] ?? null;

        if ($existing !== null) {
            // Same initiation operation retried: the provider answers with
            // the SAME session (reference + redirect URL) — one provider
            // payment per idempotency key, ever.
            $reference = $existing;
        } else {
            $reference = 'fakesn-' . OpaqueId::generate();

            $this->sessions[$reference] = $request;
            $this->sessionByKey[$request->idempotencyKey] = $reference;
        }

        return new PaymentGatewayResult(
            reference: $reference,
            redirectUrl: '/webhooks/fake/pay-sandbox?ref=' . $reference,
            rawStatus: 'pending',
            expiresAtSeconds: time() + PaymentRules::ATTEMPT_TTL_SECONDS,
        );
    }

    public function verifyWebhook(IncomingWebhook $webhook): VerifiedPaymentEvent
    {
        // (1) Signature: HMAC-SHA256 over the raw body with the env secret.
        $signature = $webhook->header(self::SIGNATURE_HEADER);

        if ($signature === '') {
            throw WebhookSignatureInvalid::forMissingHeader(self::SIGNATURE_HEADER);
        }

        if (! hash_equals($this->sign($webhook->rawBody), $signature)) {
            throw WebhookSignatureInvalid::forProvider(self::PROVIDER_ID);
        }

        // (2) Payload floor: parse + required keys (failure is still a
        // verification failure — PAY-003 posture; body never echoed).
        $payload = json_decode($webhook->rawBody, true);

        if (! is_array($payload)) {
            throw WebhookSignatureInvalid::forMalformedPayload(self::PROVIDER_ID);
        }

        foreach (self::REQUIRED_KEYS as $key) {
            if (! isset($payload[$key]) || $payload[$key] === '') {
                throw WebhookSignatureInvalid::forMalformedPayload(self::PROVIDER_ID);
            }
        }

        $eventKind = (string) $payload['event_kind'];

        // P1-RF-02: refund events carry the identity SPLIT — the
        // movement id (transaction_id), the original capture
        // (capture_id, optional), and the custom_id correlation
        // reference (refund_ref, optional — absent = the webhook
        // carries no correlation and the lane resolves it through the
        // refund-resource lookup, never by amount).
        if ($eventKind === 'refund_processed') {
            $movementId = (string) $payload['transaction_id'];
            $customId   = isset($payload['refund_ref']) && $payload['refund_ref'] !== '' ? (string) $payload['refund_ref'] : null;
            $captureId  = isset($payload['capture_id']) && $payload['capture_id'] !== '' ? (string) $payload['capture_id'] : null;

            return new VerifiedPaymentEvent(
                providerEventId: (string) $payload['event_id'],
                providerTxnId: $movementId,
                eventKind: $eventKind,
                amountMinor: (int) $payload['amount_minor'],
                currency: (string) $payload['currency'],
                orderReference: (string) $payload['order_reference'],
                rawRedactedPayload: $this->redact($payload),
                providerRefundId: $movementId,
                providerCaptureId: $captureId,
                customId: $customId,
            );
        }

        return new VerifiedPaymentEvent(
            providerEventId: (string) $payload['event_id'],
            providerTxnId: (string) $payload['transaction_id'],
            eventKind: $eventKind,
            amountMinor: (int) $payload['amount_minor'],
            currency: (string) $payload['currency'],
            orderReference: (string) $payload['order_reference'],
            rawRedactedPayload: $this->redact($payload),
        );
    }

    public function refund(RefundGatewayRequest $request): RefundGatewayResult
    {
        $this->refundCalls[] = [
            'refund_ref'          => $request->refundRef,
            'provider_request_id' => $request->providerRequestId,
            'amount_minor'        => $request->amountMinor,
            'currency'            => $request->currency,
        ];

        if ($this->failNextRefund) {
            $this->failNextRefund = false;

            throw GatewayUnavailable::forProvider(self::PROVIDER_ID . ' refund transport failed (scripted)');
        }

        if ($this->scriptedRefundResult !== null) {
            return $this->scriptedRefundResult;
        }

        // Provider-side idempotency: the SAME operation key replays the
        // SAME movement (never a second provider refund); distinct keys
        // get distinct movements — the real adapter's contract.
        $movementId = $this->refundMovementByKey[$request->providerRequestId] ?? ('RFK-' . OpaqueId::generate());

        $this->refundMovementByKey[$request->providerRequestId] = $movementId;

        return new RefundGatewayResult(
            refundId: $movementId,
            status: 'processed',
            rawStatus: 'processed',
        );
    }

    public function refundResource(string $providerRefundId): ?RefundGatewayResource
    {
        if ($this->failNextRefundResource) {
            $this->failNextRefundResource = false;

            throw GatewayUnavailable::forProvider(self::PROVIDER_ID . ' refund-resource lookup transport failed (scripted)');
        }

        // Only scripted answers resolve: the fake never GUESSES a
        // correlation — an unscripted movement is unknown, exactly the
        // "provider reports no such movement" posture of the real lookup.
        return $this->scriptedRefundResources[$providerRefundId] ?? null;
    }

    public function statusFor(string $providerReference): ?PaymentGatewayStatus
    {
        $request = $this->sessions[$providerReference] ?? null;

        if ($request === null) {
            return null;
        }

        return new PaymentGatewayStatus(
            providerTxnId: 'ftxn-' . $providerReference,
            status: 'succeeded',
            amountMinor: $request->amountMinor,
            currency: $request->currency,
        );
    }

    /**
     * PAY-005 (wave 4): the fake's capture — the deterministic peer of
     * statusFor: a known session reference captures at the session's own
     * server-known amount (the fake has no approval step to refuse; the
     * sandbox webhook flow remains the other confirmation path, and both
     * idempotently co-exist through the settlement anchor). An unknown
     * reference is a flow error, not a verdict — fail closed.
     */
    public function capture(string $providerReference, string $idempotencyKey): PaymentGatewayStatus
    {
        $request = $this->sessions[$providerReference] ?? null;

        if ($request === null) {
            throw GatewayUnavailable::forProvider('fake (unknown capture reference ' . $providerReference . ' — capture must follow createPayment)');
        }

        return new PaymentGatewayStatus(
            providerTxnId: 'ftxn-' . $providerReference,
            status: 'succeeded',
            amountMinor: $request->amountMinor,
            currency: $request->currency,
        );
    }

    // ------------------------------------------------------------------
    // Sandbox/test-only affordances (deliberately NOT on the interface:
    // the sandbox page and tests act as the "provider side" and need to
    // sign/lookup; production adapters never expose their secrets)
    // ------------------------------------------------------------------

    /** Sign a raw webhook body exactly as the provider would. */
    public function sign(string $rawBody): string
    {
        return hash_hmac('sha256', $rawBody, $this->secret());
    }

    /** Look up the payment session a redirect reference points at. */
    public function lookupReference(string $reference): ?PaymentGatewayRequest
    {
        return $this->sessions[$reference] ?? null;
    }

    /** P1-RF-02: script a refund-resource lookup answer (null = unknown). */
    public function scriptRefundResource(string $providerRefundId, ?RefundGatewayResource $resource): void
    {
        $this->scriptedRefundResources[$providerRefundId] = $resource;
    }

    /**
     * Build a signed sandbox webhook body for an order outcome (the
     * sandbox trigger composes the provider-side notification here).
     *
     * P1-RF-02: refund events may carry the refund identity split
     * (refundRef custom correlation + the original capture).
     *
     * @return array{rawBody: string, headers: array<string, string>}
     */
    public function buildSandboxWebhook(
        string $orderReference,
        int $amountMinor,
        string $currency,
        string $eventKind,
        ?string $providerEventId = null,
        ?string $providerTxnId = null,
        ?string $refundRef = null,
        ?string $captureId = null,
    ): array {
        $payload = [
            'event_id'       => $providerEventId ?? 'evt-' . OpaqueId::generate(),
            'transaction_id' => $providerTxnId ?? 'ftxn-' . OpaqueId::generate(),
            'event_kind'     => $eventKind,
            'order_reference' => $orderReference,
            'amount_minor'   => $amountMinor,
            'currency'       => $currency,
        ];

        if ($refundRef !== null && $refundRef !== '') {
            $payload['refund_ref'] = $refundRef;
        }

        if ($captureId !== null && $captureId !== '') {
            $payload['capture_id'] = $captureId;
        }

        $rawBody = (string) json_encode($payload, JSON_UNESCAPED_SLASHES);

        return [
            'rawBody'  => $rawBody,
            'headers'  => [self::SIGNATURE_HEADER => $this->sign($rawBody)],
        ];
    }

    /**
     * Whitelist redaction (PAY-005): only the documented fake-webhook
     * keys survive — no secrets, no card data, no raw echo.
     *
     * @param array<string, mixed> $payload
     */
    private function redact(array $payload): string
    {
        $redacted = [];

        foreach (self::PAYLOAD_KEYS as $key) {
            if (array_key_exists($key, $payload)) {
                $redacted[$key] = $payload[$key];
            }
        }

        $encoded = (string) json_encode($redacted, JSON_UNESCAPED_SLASHES);

        return $encoded === '' ? '{"redacted":"empty"}' : $encoded;
    }

    /**
     * Webhook secret (env-overridable). The 'dev-secret' default exists
     * ONLY outside production (ADR-0027, audit PAY-004): under production
     * an unset payment.fakeWebhookSecret is a hard failure — the fake
     * adapter itself is already refused at boot there, this is the
     * defense-in-depth layer. NEVER logged, never echoed (PRD §14.1 L6).
     */
    private function secret(): string
    {
        $secret = (string) env('payment.fakeWebhookSecret', '');

        if ($secret === '') {
            if (PaymentRules::bootEnvironment() === 'production') {
                throw new \RuntimeException(
                    'payment.fakeWebhookSecret is required under production (ADR-0027): refusing to sign or '
                    . 'verify fake webhooks with the public dev-secret default.',
                );
            }

            return 'dev-secret';
        }

        return $secret;
    }
}
