<?php

declare(strict_types=1);

namespace Modules\Payment\Infrastructure\Adapters\PayPal;

use Common\Money\Money;
use Common\Time\Clock;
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
use Modules\Payment\Domain\Exceptions\UnsupportedCurrency;
use Modules\Payment\Domain\Exceptions\WebhookSignatureInvalid;
use Throwable;

/**
 * REAL PayPal adapter (DEC-006 = PayPal, owner-confirmed 2026-12-22;
 * ADR-0021) over the frozen PaymentGatewayInterface seam — the Order
 * domain never learns a PayPal fact, provider concerns stay inside
 * this adapter family.
 *
 * API surface (Orders v2 + Webhooks v1, PayPal REST):
 *   - createPayment  POST /v2/checkout/orders (intent CAPTURE; server
 *                    created session; approve link = buyer redirect)
 *   - statusFor      GET  /v2/checkout/orders/{id} (reconciliation)
 *   - refund         POST /v2/payments/captures/{captureId}/refund
 *   - verifyWebhook  POST /v1/notifications/verify-webhook-signature
 *                    (PayPal's official verification service — the
 *                    transmission headers + webhook id + event are
 *                    validated BY PayPal, not re-implemented locally)
 *
 * Security posture (owner requirements, all enforced here):
 *   - amounts/currency ALWAYS come from the server-verified order
 *     snapshot through PaymentGatewayRequest — nothing from the
 *     frontend is ever trusted;
 *   - webhook authenticity = PayPal's official verify endpoint; ANY
 *     failure (missing header, malformed body, FAILURE verdict,
 *     transport failure) throws WebhookSignatureInvalid — never a
 *     soft pass;
 *   - webhook payload handed onward ONLY as the whitelist-REDACTED
 *     VerifiedPaymentEvent (never the raw provider body);
 *   - credentials only from the environment (PayPalEnvironment);
 *   - currency capability checked against PayPal's OFFICIAL REST
 *     currency list BEFORE any provider call — IDR is NOT on that
 *     list (checked 2026-12-22, developer.paypal.com/api/codes/
 *     currency, page dated 2026-11-25) so IDR orders fail closed
 *     with UnsupportedCurrency::forProvider instead of a doomed
 *     provider call; the IDR payment route is an owner decision
 *     (docs/audit/EXTERNAL-INTEGRATION-PLAN.md §PayPal).
 *
 * MOCK vs REAL evidence note: unit tests script this adapter through
 * a fake transport — they prove request/response CONTRACTS only.
 * Sandbox verification (real sandbox creds) and live verification are
 * owner-side steps per docs/audit/EXTERNAL-INTEGRATION-PLAN.md; this
 * adapter defaults to the SANDBOX base URL so a misconfigured
 * deployment cannot silently hit live.
 *
 * @covers PAY-002 PAY-003 PAY-006 PAY-007 (DEC-006 closed: PayPal)
 */
final class PayPalPaymentGateway implements PaymentGatewayInterface
{
    public const PROVIDER_ID = 'paypal';

    private const ORDERS_PATH = '/v2/checkout/orders';

    private const CAPTURES_REFUND_PATH = '/v2/payments/captures/';

    private const REFUNDS_PATH = '/v2/payments/refunds';

    private const VERIFY_WEBHOOK_PATH = '/v1/notifications/verify-webhook-signature';

    /**
     * PayPal REST-API supported currencies (official list,
     * developer.paypal.com/api/codes/currency, checked 2026-12-22 —
     * page last updated 2026-11-25). NOTE: IDR is NOT on this list.
     * Zero-decimal PayPal currencies (HUF, JPY, TWD) cannot be
     * marketplace order currencies (IDR/USD) so the minor-unit scale
     * mismatch they would cause is unreachable by construction.
     */
    public const REST_CURRENCIES = [
        'AUD', 'BRL', 'CAD', 'CNY', 'CZK', 'DKK', 'EUR', 'HKD', 'HUF',
        'ILS', 'JPY', 'MYR', 'MXN', 'TWD', 'NZD', 'NOK', 'PHP', 'PLN',
        'GBP', 'RUB', 'SGD', 'SEK', 'CHF', 'THB', 'USD',
    ];

    /** Transmission headers the official verification service needs. */
    private const TRANSMISSION_HEADERS = [
        'PayPal-Auth-Algo',
        'PayPal-Cert-Url',
        'PayPal-Transmission-Id',
        'PayPal-Transmission-Sig',
        'PayPal-Transmission-Time',
    ];

    /** Whitelisted keys kept in the REDACTED webhook payload (PAY-005). */
    private const REDACT_KEYS = ['id', 'event_type', 'create_time', 'resource'];

    /** Whitelisted keys kept from resource (nested level). */
    private const REDACT_RESOURCE_KEYS = ['id', 'status', 'amount', 'custom_id', 'links'];

    /**
     * P2-FIN-RR-11: the configured PayPal API origin, parsed once and
     * cached for every untrusted `up` link comparison.
     *
     * @var array{host: string, port: int}|null
     */
    private ?array $trustedApiOrigin = null;

    public function __construct(
        private readonly PayPalEnvironment $environment,
        private readonly PayPalHttpTransport $transport,
        private readonly PayPalOAuthToken $oauth,
        private readonly Clock $clock,
    ) {
    }

    /** Adapter id — webhook routing + adapter selection. */
    public function provider(): string
    {
        return self::PROVIDER_ID;
    }

    /**
     * Build from environment values (transport = live cURL). Missing
     * credentials fail loud on first use — fail-closed, never a silent
     * fallback to any other provider.
     */
    public static function fromEnvironment(?Clock $clock = null): self
    {
        $environment = PayPalEnvironment::fromEnvironment();
        $transport   = new CurlPayPalHttpTransport();
        $clock     ??= service('clock');

        return new self(
            $environment,
            $transport,
            new PayPalOAuthToken($environment, $transport, $clock),
            $clock,
        );
    }

    // ----------------------------------------------------------------
    // PAY-002: server-side payment session creation (Orders v2)
    // ----------------------------------------------------------------

    public function createPayment(PaymentGatewayRequest $request): PaymentGatewayResult
    {
        $this->assertProviderCurrency($request->currency);

        $payload = [
            'intent'          => 'CAPTURE',
            'purchase_units' => [
                [
                    'reference_id' => (string) $request->orderId,
                    'custom_id'    => $request->orderNumber,
                    'description'  => 'Order ' . $request->orderNumber,
                    'amount'       => [
                        'currency_code' => $request->currency,
                        'value'         => Money::fromMinor($request->amountMinor, $request->currency)->toDecimalString(),
                    ],
                ],
            ],
        ];

        $json = $this->api(
            'POST',
            self::ORDERS_PATH,
            (string) json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            ['PayPal-Request-Id' => $request->idempotencyKey],
        );

        $id     = $this->stringAt($json, 'id');
        $status = $this->stringAt($json, 'status');

        if ($id === '' || $status === '') {
            throw GatewayUnavailable::forFailure('paypal', 'order creation response missing id/status');
        }

        $approveUrl = null;

        foreach (($json['links'] ?? []) as $link) {
            if (is_array($link) && ($link['rel'] ?? '') === 'approve' && isset($link['href']) && is_string($link['href'])) {
                $approveUrl = $link['href'];
                break;
            }
        }

        return new PaymentGatewayResult(
            reference: $id,
            redirectUrl: $approveUrl,
            rawStatus: $status,
            expiresAtSeconds: $this->clock->now()->getTimestamp() + PaymentRules::ATTEMPT_TTL_SECONDS,
        );
    }

    // ----------------------------------------------------------------
    // PAY-005 (wave 4): server-side capture of an approved order
    // ----------------------------------------------------------------

    /**
     * POST /v2/checkout/orders/{id}/capture — the merchant backend moves
     * the money AFTER the buyer approved the session (PAY-005; wave 4:
     * this closes the gap where a real PayPal checkout could never
     * complete because nothing ever captured).
     *
     * Contract: the response's purchase_units[0].payments.captures[0]
     * carries the capture id + the actually-taken amount; COMPLETED maps
     * 'succeeded', DECLINED maps 'failed' (the webhook PAYMENT.CAPTURE.*
     * lanes own the failure-state transitions — the capture-on-return
     * caller only settles successes). The idempotency key rides the
     * PayPal-Request-Id header so a retried landing replays the SAME
     * provider capture, and a 422 (order not approved yet) is a typed
     * GatewayUnavailable — the caller lands safely without the buyer
     * being charged or misled.
     */
    public function capture(string $providerReference, string $idempotencyKey): PaymentGatewayStatus
    {
        $reference = trim($providerReference);

        if ($reference === '') {
            throw GatewayUnavailable::forFailure('paypal', 'capture requested with an empty provider reference');
        }

        $json = $this->api(
            'POST',
            self::ORDERS_PATH . '/' . rawurlencode($reference) . '/capture',
            '',
            ['PayPal-Request-Id' => $idempotencyKey],
        );

        $capture = null;

        foreach (($json['purchase_units'] ?? []) as $unit) {
            if (! is_array($unit)) {
                continue;
            }

            foreach (($unit['payments']['captures'] ?? []) as $candidate) {
                if (is_array($candidate) && isset($candidate['id'], $candidate['amount']) && is_array($candidate['amount'])) {
                    $capture = $candidate;
                    break 2;
                }
            }
        }

        if ($capture === null) {
            throw GatewayUnavailable::forFailure('paypal', 'capture response carries no capture resource (HTTP 201 but no capture)');
        }

        $amount = $capture['amount'];

        return new PaymentGatewayStatus(
            providerTxnId: $this->stringAt($capture, 'id'),
            status: $this->mapOrderStatus($this->stringAt($json, 'status')),
            amountMinor: $this->minorFromAmount($amount),
            currency: $this->stringAt($amount, 'currency_code'),
        );
    }

    // ----------------------------------------------------------------
    // PAY-006: status inquiry by provider reference (reconciliation)
    // ----------------------------------------------------------------

    public function statusFor(string $providerReference): ?PaymentGatewayStatus
    {
        $reference = trim($providerReference);

        if ($reference === '') {
            return null;
        }

        $response = $this->tryApi('GET', self::ORDERS_PATH . '/' . rawurlencode($reference));

        if ($response->status === 404) {
            return null; // provider reports no such reference
        }

        if (! $response->ok() || ($json = $response->json()) === null) {
            throw GatewayUnavailable::forFailure('paypal', 'status inquiry failed (HTTP ' . $response->status . ')');
        }

        $status = $this->stringAt($json, 'status');

        $amount = null;

        foreach (($json['purchase_units'] ?? []) as $unit) {
            if (! is_array($unit)) {
                continue;
            }

            // Prefer the capture's amount (what was actually taken).
            foreach (($unit['payments']['captures'] ?? []) as $capture) {
                if (is_array($capture) && isset($capture['amount'], $capture['id'])) {
                    $amount ??= $capture['amount'];
                    $captureId ??= (string) $capture['id'];
                }
            }

            $amount ??= $unit['amount'] ?? null;
        }

        if ($amount === null || ! is_array($amount)) {
            throw GatewayUnavailable::forFailure('paypal', 'status inquiry response missing amount');
        }

        return new PaymentGatewayStatus(
            providerTxnId: $captureId ?? $this->stringAt($json, 'id'),
            status: $this->mapOrderStatus($status),
            amountMinor: $this->minorFromAmount($amount),
            currency: $this->stringAt($amount, 'currency_code'),
        );
    }

    // ----------------------------------------------------------------
    // PAY-007: refunds (captures refund endpoint)
    // ----------------------------------------------------------------

    public function refund(RefundGatewayRequest $request): RefundGatewayResult
    {
        $this->assertProviderCurrency($request->currency);

        $payload = [
            'amount' => [
                'currency_code' => $request->currency,
                'value'         => Money::fromMinor($request->amountMinor, $request->currency)->toDecimalString(),
            ],
        ];

        // P1-RF-02 (financial P1 follow-up, Batch B): the stable
        // marketplace operation reference rides the refund request body's
        // custom_id — PayPal's documented correlation field for refunds
        // (it returns in the refund resource and rides the webhook when
        // the provider carries it; the webhook lane falls back to the
        // refund-resource lookup when it does not — never amount).
        $payload['custom_id'] = $request->refundRef;

        if ($request->reason !== '') {
            // note_to_payer max length 255 (PayPal API contract).
            $payload['note_to_payer'] = mb_substr($request->reason, 0, 255);
        }

        $json = $this->api(
            'POST',
            self::CAPTURES_REFUND_PATH . rawurlencode($request->providerTxnId) . '/refund',
            (string) json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            // The operation-specific idempotency key (PayPal-Request-Id
            // per PayPal's REST request rules): the caller-derived key of
            // THIS refund operation — never "{captureId}+{amount}" (two
            // distinct same-amount operations must never share a key).
            ['PayPal-Request-Id' => $request->providerRequestId],
        );

        $refundId = $this->stringAt($json, 'id');

        if ($refundId === '') {
            throw GatewayUnavailable::forFailure('paypal', 'refund response missing id');
        }

        return new RefundGatewayResult(
            refundId: $refundId,
            status: $this->mapRefundStatus($this->stringAt($json, 'status')),
            rawStatus: $this->stringAt($json, 'status'),
        );
    }

    /**
     * P1-RF-02: GET /v2/payments/refunds/{refundId} — the provider refund
     * RESOURCE lookup. The resource carries the movement's custom_id (the
     * marketplace refundRef when the refund was ours), the up link back
     * to the ORIGINAL capture, and the provider's refund STATUS (the
     * retry/recovery follow-up: COMPLETED→processed, PENDING→approved,
     * CANCELLED|FAILED→rejected; any OTHER provider vocabulary is
     * UNRESOLVED — never guessed into a terminal state). 404 answers
     * null (unknown movement — NOT proof no refund happened); a
     * well-formed-looking response missing a mandatory identity/amount/
     * currency/status field fails CLOSED as GatewayUnavailable.
     *
     * P1-FIN-RR-04 (strict provider resource identity): the resource's
     * identity fields come ONLY from the RESPONSE body — the request path
     * id is NEVER echoed into the DTO. The response's `id` is the
     * movement identity the caller compares (a response answering a
     * DIFFERENT id than requested carries that ACTUAL id, so the
     * recovery/webhook lanes' exact-match verification refuses it —
     * never a tautological match); a response without `id` fails closed
     * as a malformed resource contract (an identity never fabricated
     * from the request); custom_id stays null when the response carries
     * none (never substituted).
     */
    public function refundResource(string $providerRefundId): ?RefundGatewayResource
    {
        $refundId = trim($providerRefundId);

        if ($refundId === '') {
            return null;
        }

        $response = $this->tryApi('GET', self::REFUNDS_PATH . '/' . rawurlencode($refundId));

        if ($response->status === 404) {
            return null;
        }

        if (! $response->ok() || ($json = $response->json()) === null) {
            throw GatewayUnavailable::forFailure('paypal', 'refund resource lookup failed (HTTP ' . $response->status . ')');
        }

        $amount = $json['amount'] ?? null;

        if (! is_array($amount)) {
            throw GatewayUnavailable::forFailure('paypal', 'refund resource response missing amount');
        }

        // P1-FIN-RR-04: the ACTUAL movement identity — parsed from the
        // response, never the request path.
        $actualId = $this->stringAt($json, 'id');

        if ($actualId === '') {
            throw GatewayUnavailable::forFailure('paypal', 'refund resource response missing id');
        }

        $rawStatus = $this->stringAt($json, 'status');

        if ($rawStatus === '') {
            // WP-2 fail-closed: a successful HTTP answer without the
            // provider's status is a malformed resource contract, never
            // an assumed verdict.
            throw GatewayUnavailable::forFailure('paypal', 'refund resource response missing status');
        }

        $currency = $this->stringAt($amount, 'currency_code');

        if ($currency === '') {
            throw GatewayUnavailable::forFailure('paypal', 'refund resource response missing currency');
        }

        $customId = $this->stringAt($json, 'custom_id');

        return new RefundGatewayResource(
            refundId: $actualId,
            customId: $customId !== '' ? $customId : null,
            captureId: $this->captureIdFromLinks($json),
            amountMinor: $this->minorFromAmount($amount),
            currency: $currency,
            status: $this->mapRefundStatus($rawStatus),
            rawStatus: $rawStatus,
        );
    }

    // ----------------------------------------------------------------
    // PAY-003: webhook verification (PayPal's official service)
    // ----------------------------------------------------------------

    public function verifyWebhook(IncomingWebhook $webhook): VerifiedPaymentEvent
    {
        // (1) Transmission headers present (case-insensitive lookup).
        $transmission = [];

        foreach (self::TRANSMISSION_HEADERS as $header) {
            $value = $webhook->header($header);

            if ($value === '') {
                throw WebhookSignatureInvalid::forMissingHeader($header);
            }

            $transmission[$header] = $value;
        }

        // (2) Payload floor (failure is a verification failure — the
        // body is never echoed).
        $event = json_decode($webhook->rawBody, true);

        if (! is_array($event)) {
            throw WebhookSignatureInvalid::forMalformedPayload(self::PROVIDER_ID);
        }

        $eventId = $this->stringAt($event, 'id');
        $eventType = $this->stringAt($event, 'event_type');

        if ($eventId === '' || $eventType === '') {
            throw WebhookSignatureInvalid::forMalformedPayload(self::PROVIDER_ID);
        }

        // (3) PayPal's official verification service: the transmission
        // material + our webhook id + the exact event object go back to
        // PayPal, which answers SUCCESS or FAILURE.
        $verifyPayload = [
            'auth_algo'        => $transmission['PayPal-Auth-Algo'],
            'cert_url'         => $transmission['PayPal-Cert-Url'],
            'transmission_id'  => $transmission['PayPal-Transmission-Id'],
            'transmission_sig' => $transmission['PayPal-Transmission-Sig'],
            'transmission_time' => $transmission['PayPal-Transmission-Time'],
            'webhook_id'       => $this->environment->webhookId,
            'webhook_event'    => $event,
        ];

        $json = $this->api(
            'POST',
            self::VERIFY_WEBHOOK_PATH,
            (string) json_encode($verifyPayload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            [],
        );

        $verdict = $this->stringAt($json, 'verification_status');

        if (strtoupper($verdict) !== 'SUCCESS') {
            throw WebhookSignatureInvalid::forProvider(self::PROVIDER_ID);
        }

        // (4) Signature-verified payload -> whitelist-rebuilt event.
        return $this->buildVerifiedEvent($eventId, $eventType, $event);
    }

    // ----------------------------------------------------------------
    // Internals
    // ----------------------------------------------------------------

    /**
     * Provider capability gate: PayPal's OFFICIAL REST currency list —
     * the marketplace set (IDR/USD) is checked by the commands; this is
     * the provider-side half (e.g. IDR is NOT PayPal-processable).
     *
     * @throws UnsupportedCurrency currency outside PayPal's REST list
     */
    private function assertProviderCurrency(string $currency): void
    {
        if (! in_array(strtoupper(trim($currency)), self::REST_CURRENCIES, true)) {
            throw UnsupportedCurrency::forProvider(self::PROVIDER_ID, $currency, self::REST_CURRENCIES);
        }
    }

    /**
     * @param array<string, string> $extraHeaders
     *
     * @return array<string, mixed>
     */
    private function api(string $method, string $path, string $body, array $extraHeaders = []): array
    {
        $response = $this->tryApi($method, $path, $body, $extraHeaders);

        if (! $response->ok() || ($json = $response->json()) === null) {
            throw GatewayUnavailable::forFailure('paypal', 'API call failed (HTTP ' . $response->status . ')');
        }

        return $json;
    }

    /**
     * @param array<string, string> $extraHeaders
     */
    private function tryApi(string $method, string $path, string $body = '', array $extraHeaders = []): PayPalHttpResponse
    {
        $headers = array_merge([
            'Authorization' => 'Bearer ' . $this->oauth->bearerToken(),
            'Content-Type'  => 'application/json',
        ], $extraHeaders);

        try {
            return $this->transport->send(
                $method,
                $this->environment->apiBaseUrl . $path,
                $headers,
                $body,
            );
        } catch (PayPalTransportFailure $failure) {
            throw GatewayUnavailable::forFailure('paypal', $failure->getMessage());
        }
    }

    /** PayPal order status -> adapter status vocabulary (PAY-006). */
    private function mapOrderStatus(string $raw): string
    {
        return match (strtoupper($raw)) {
            'COMPLETED' => 'succeeded',
            'CREATED', 'APPROVED', 'PENDING' => 'pending',
            'VOIDED' => 'expired',
            default => 'failed',
        };
    }

    /**
     * PayPal refund status -> adapter status vocabulary (PAY-007; P1-RF-02
     * follow-up). The documented refund_status enum is CANCELLED | FAILED |
     * PENDING | COMPLETED (developer.paypal.com/api/payments/v2/
     * definitions/refund_status, checked 2026-12-24) — mapped deliberately:
     * COMPLETED→processed, PENDING→approved, CANCELLED/FAILED→rejected.
     * Any OTHER vocabulary is UNRESOLVED — fail closed: an unknown status
     * must never release the reservation as a rejection guess (the caller
     * keeps the operation open for investigation).
     */
    private function mapRefundStatus(string $raw): string
    {
        return match (strtoupper($raw)) {
            'COMPLETED' => 'processed',
            'PENDING' => 'approved',
            'CANCELLED', 'FAILED' => 'rejected',
            default => 'unresolved',
        };
    }

    /**
     * Verified event from the signature-verified payload — amounts,
     * currency, capture id, and order reference come from the
     * PAYLOAD PayPal just verified, and the outgoing payload is
     * whitelist-rebuilt (PAY-005).
     *
     * P1-RF-02 (financial P1 follow-up, Batch B): a refund event's
     * resource is the REFUND movement — its `id` is the provider refund
     * id (NOT the capture), the ORIGINAL capture rides the resource's
     * up link, and custom_id is the marketplace operation reference.
     * The refund identity rides the event EXPLICITLY; a missing
     * custom_id stays NULL (the lane resolves it through the
     * refund-resource lookup, never by amount).
     */
    private function buildVerifiedEvent(string $eventId, string $eventType, array $event): VerifiedPaymentEvent
    {
        $resource = $event['resource'] ?? null;

        if (! is_array($resource)) {
            throw WebhookSignatureInvalid::forMalformedPayload(self::PROVIDER_ID);
        }

        $resourceId = $this->stringAt($resource, 'id');

        if ($resourceId === '') {
            throw WebhookSignatureInvalid::forMalformedPayload(self::PROVIDER_ID);
        }

        $amount = $resource['amount'] ?? null;

        if (! is_array($amount)) {
            throw WebhookSignatureInvalid::forMalformedPayload(self::PROVIDER_ID);
        }

        $currency = $this->stringAt($amount, 'currency_code');
        $value     = $this->stringAt($amount, 'value');

        try {
            $amountMinor = Money::fromDecimal($value, $currency)->minor;
        } catch (Throwable) {
            throw WebhookSignatureInvalid::forMalformedPayload(self::PROVIDER_ID);
        }

        $isRefundEvent = $this->mapEventKind($eventType) === 'refund_processed';

        if ($isRefundEvent) {
            // Refund movement resource: custom_id = the marketplace
            // operation reference when the refund was OURS; the original
            // capture from the up link. No amount-based fallback exists.
            $customId = $this->stringAt($resource, 'custom_id');

            return new VerifiedPaymentEvent(
                providerEventId: $eventId,
                providerTxnId: $resourceId,
                eventKind: $this->mapEventKind($eventType),
                amountMinor: $amountMinor,
                currency: $currency,
                orderReference: $customId !== '' ? $customId : $resourceId,
                rawRedactedPayload: $this->redact($eventId, $eventType, $resource),
                providerRefundId: $resourceId,
                providerCaptureId: $this->captureIdFromLinks($resource),
                customId: $customId !== '' ? $customId : null,
            );
        }

        // Payment events: providerTxnId = the CAPTURE id; order reference
        // from custom_id — UNCHANGED behavior.
        $orderReference = $this->stringAt($resource, 'custom_id');

        if ($currency === '' || $value === '' || $orderReference === '') {
            // No amount / currency / order anchor -> the event cannot be
            // matched to an order; treat as malformed (never guessed).
            throw WebhookSignatureInvalid::forMalformedPayload(self::PROVIDER_ID);
        }

        return new VerifiedPaymentEvent(
            providerEventId: $eventId,
            providerTxnId: $resourceId,
            eventKind: $this->mapEventKind($eventType),
            amountMinor: $amountMinor,
            currency: $currency,
            orderReference: $orderReference,
            rawRedactedPayload: $this->redact($eventId, $eventType, $resource),
        );
    }

    /**
     * The ORIGINAL capture id behind a refund resource: the documented
     * `up` link relationship (…/v2/payments/captures/{id}). Null when the
     * resource carries no VALID up link — the lane treats that as missing
     * correlation metadata (held for reconciliation), never a guess.
     *
     * P2-RR-09: a missing, blank, malformed (non-captures path), or
     * FOREIGN-host up link yields null exactly like an absent one — a
     * resource that cannot PROVE its original-capture relationship is
     * never treated as a match (the recovery lane's provider-specific
     * capture-identity requirement consumes this posture).
     *
     * P2-FIN-RR-11: the trust anchor is the CONFIGURED PayPal API origin
     * (`payment.paypal.apiBaseUrl` — sandbox or live, deployment-selected),
     * compared as a normalized HTTPS origin — never a `*.paypal.com`
     * suffix match, never a response-supplied host. Invalid `up` links are
     * ignored; CONFLICTING valid `up` links are ambiguous and fail closed.
     *
     * @param array<string, mixed> $resource
     */
    private function captureIdFromLinks(array $resource): ?string
    {
        $captureIds = [];

        foreach (($resource['links'] ?? []) as $link) {
            if (! is_array($link) || ($link['rel'] ?? '') !== 'up') {
                continue;
            }

            $href = isset($link['href']) && is_string($link['href']) ? $link['href'] : '';

            if ($href === '') {
                continue;
            }

            $captureId = $this->captureIdFromUpLinkHref($href);

            if ($captureId !== null && ! in_array($captureId, $captureIds, true)) {
                $captureIds[] = $captureId;
            }
        }

        // P2-FIN-RR-11: two DIFFERENT valid up links are ambiguous — fail
        // closed on the conflict instead of trusting the first one.
        if (count($captureIds) > 1) {
            return null;
        }

        return $captureIds[0] ?? null;
    }

    /**
     * Strict untrusted-URL parsing of the `up` link (P2-FIN-RR-11). The
     * href is DATA to parse, never a URL to fetch: no HTTP request, no
     * redirect, no DNS lookup. It yields a capture id ONLY when it is an
     * absolute HTTPS URL whose normalized origin equals the CONFIGURED
     * PayPal API origin and whose path is exactly the documented capture
     * resource with one opaque identifier segment. Any other shape —
     * relative, protocol-relative, non-HTTPS, foreign-origin, user-info,
     * non-default port, query/fragment, malformed/encoded path, whitespace,
     * control characters, backslash — returns null.
     */
    private function captureIdFromUpLinkHref(string $href): ?string
    {
        $origin = $this->trustedApiOrigin();

        // Reject whitespace/control characters/backslashes ANYWHERE instead
        // of trimming or repairing untrusted input.
        if (preg_match('/[\s\x00-\x1F\x7F\\\\]/', $href) === 1) {
            return null;
        }

        $parts = parse_url($href);

        if (! is_array($parts)) {
            return null;
        }

        // Absolute HTTPS only: root-relative (/...), path-relative (v2/...),
        // protocol-relative (//host/...), and every non-HTTPS scheme fail
        // closed here.
        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return null;
        }

        // No user-info (user:pass@host): an authority trick must never
        // masquerade as the configured host.
        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        // EXACT configured host (lowercase-normalized) — never a suffix
        // match and never a `*.paypal.com` wildcard.
        if (strtolower((string) ($parts['host'] ?? '')) !== $origin['host']) {
            return null;
        }

        // Default-port semantics: omitted == 443. Any other port fails
        // closed; when the configured origin carries an explicit port, the
        // href must carry the SAME port (or the default when it is 443).
        $port = $parts['port'] ?? 443;

        if (! is_int($port) || $port !== $origin['port']) {
            return null;
        }

        // No query string and no fragment: the capture relationship needs
        // neither, and either could smuggle an ambiguous identity.
        if (isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }

        $path = (string) ($parts['path'] ?? '');

        // EXACT documented capture resource path with exactly one opaque
        // identifier segment. The identifier is NEVER urldecoded: encoded
        // separators/traversal (%2F, %2E) fail the character policy.
        if (preg_match('#^/v2/payments/captures/([A-Za-z0-9_-]+)$#', $path, $match) !== 1) {
            return null;
        }

        return $match[1];
    }

    /**
     * The trusted PayPal API origin, parsed ONCE from the configured
     * `payment.paypal.apiBaseUrl` (sandbox or live — the deployment-selected
     * value, never a response-supplied host).
     *
     * An invalid configured origin (non-HTTPS, missing host, user-info,
     * query/fragment, a path, or an invalid port) fails the adapter CLOSED:
     * a misconfigured adapter must never fall back to trusting an arbitrary
     * response link.
     *
     * @return array{host: string, port: int}
     */
    private function trustedApiOrigin(): array
    {
        if ($this->trustedApiOrigin !== null) {
            return $this->trustedApiOrigin;
        }

        $base = $this->environment->apiBaseUrl;

        if (preg_match('/[\s\x00-\x1F\x7F\\\\]/', $base) === 1) {
            throw GatewayUnavailable::forFailure('paypal', 'configured payment.paypal.apiBaseUrl is not a valid HTTPS origin');
        }

        $parts = parse_url($base);

        if (! is_array($parts)) {
            throw GatewayUnavailable::forFailure('paypal', 'configured payment.paypal.apiBaseUrl is not a valid HTTPS origin');
        }

        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            throw GatewayUnavailable::forFailure('paypal', 'configured payment.paypal.apiBaseUrl must use the https scheme');
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw GatewayUnavailable::forFailure('paypal', 'configured payment.paypal.apiBaseUrl must be a bare HTTPS origin');
        }

        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($host === '') {
            throw GatewayUnavailable::forFailure('paypal', 'configured payment.paypal.apiBaseUrl is missing its host');
        }

        $path = (string) ($parts['path'] ?? '');

        if ($path !== '' && $path !== '/') {
            throw GatewayUnavailable::forFailure('paypal', 'configured payment.paypal.apiBaseUrl must be a bare HTTPS origin without a path');
        }

        $port = $parts['port'] ?? 443;

        if (! is_int($port) || $port < 1 || $port > 65535) {
            throw GatewayUnavailable::forFailure('paypal', 'configured payment.paypal.apiBaseUrl carries an invalid port');
        }

        return $this->trustedApiOrigin = ['host' => $host, 'port' => $port];
    }

    /** PayPal event_type -> VerifiedPaymentEvent kind vocabulary. */
    private function mapEventKind(string $eventType): string
    {
        return match ($eventType) {
            'PAYMENT.CAPTURE.COMPLETED' => 'payment_succeeded',
            'PAYMENT.CAPTURE.DENIED', 'PAYMENT.CAPTURE.DECLINED' => 'payment_failed',
            'PAYMENT.CAPTURE.REFUNDED' => 'refund_processed',
            default => $eventType, // unknown kinds ride along: recorded, no state change
        };
    }

    /**
     * Whitelist redaction (PAY-005): only event id/type/time and the
     * resource's id/status/amount/custom_id survive — payer data,
     * shipping, links, and every other provider field are dropped.
     *
     * @return array<string, mixed>
     */
    private function redact(string $eventId, string $eventType, array $resource): string
    {
        $keep = [
            'id'         => $eventId,
            'event_type' => $eventType,
        ];

        $resourceKeep = [];

        foreach (self::REDACT_RESOURCE_KEYS as $key) {
            if (array_key_exists($key, $resource)) {
                $resourceKeep[$key] = $resource[$key];
            }
        }

        $keep['resource'] = $resourceKeep;

        $encoded = (string) json_encode($keep, JSON_UNESCAPED_SLASHES);

        return $encoded === '' ? '{"redacted":"empty"}' : $encoded;
    }

    /** @param array<string, mixed> $json */
    private function stringAt(array $json, string $key): string
    {
        $value = $json[$key] ?? null;

        return is_string($value) ? $value : '';
    }

    /**
     * PayPal amount object -> marketplace minor units.
     *
     * @param array<string, mixed> $amount
     */
    private function minorFromAmount(array $amount): int
    {
        $currency = $this->stringAt($amount, 'currency_code');
        $value   = $this->stringAt($amount, 'value');

        return Money::fromDecimal($value, $currency)->minor;
    }
}
