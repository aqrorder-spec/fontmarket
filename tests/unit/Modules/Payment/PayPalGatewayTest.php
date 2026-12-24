<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Common\Money\Money;
use Modules\Payment\Domain\Contracts\Gateway\IncomingWebhook;
use Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayRequest;
use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayRequest;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use Modules\Payment\Domain\Exceptions\UnsupportedCurrency;
use Modules\Payment\Domain\Exceptions\WebhookSignatureInvalid;
use Modules\Payment\Infrastructure\Adapters\PayPal\PayPalEnvironment;
use Modules\Payment\Infrastructure\Adapters\PayPal\PayPalHttpResponse;
use Modules\Payment\Infrastructure\Adapters\PayPal\PayPalOAuthToken;
use Modules\Payment\Infrastructure\Adapters\PayPal\PayPalPaymentGateway;
use Tests\Support\Payment\AdvancingClock;
use Tests\Support\Payment\PayPalFakeTransport;
use Tests\Support\TestCase;

/**
 * PayPal adapter CONTRACT tests — MOCK ONLY (scripted fake transport;
 * no live network I/O). Per the owner's evidence rule these lanes are
 * explicitly labeled mock: they prove the adapter's request shapes
 * and response mappings against PayPal's documented REST contracts
 * (Orders v2, Captures refund v2, Webhooks verify v1), and NOTHING
 * about live/sandbox connectivity — that verification is owner-side
 * work recorded in docs/audit/EXTERNAL-INTEGRATION-PLAN.md.
 *
 * @covers PAY-002 PAY-003 PAY-006 PAY-007 (DEC-006: PayPal — adapter)
 */
final class PayPalGatewayTest extends TestCase
{
    private const BASE = 'https://api-m.sandbox.paypal.com';

    private PayPalFakeTransport $transport;

    private AdvancingClock $clock;

    private PayPalPaymentGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transport = new PayPalFakeTransport();
        $this->clock    = new AdvancingClock();

        $environment = new PayPalEnvironment(self::BASE, 'client-id-test', 'client-secret-test', 'webhook-id-test');

        $this->gateway = new PayPalPaymentGateway(
            $environment,
            $this->transport,
            new PayPalOAuthToken($environment, $this->transport, $this->clock),
            $this->clock,
        );
    }

    /** Build the adapter against an explicit configured API origin (the P2-FIN-RR-11 trust anchor). */
    private function gatewayWithBase(string $base): PayPalPaymentGateway
    {
        $environment = new PayPalEnvironment($base, 'client-id-test', 'client-secret-test', 'webhook-id-test');

        return new PayPalPaymentGateway(
            $environment,
            $this->transport,
            new PayPalOAuthToken($environment, $this->transport, $this->clock),
            $this->clock,
        );
    }

    /** Queue the OAuth token response every API call needs. */
    private function queueToken(): void
    {
        $this->transport->queueJson(200, ['access_token' => 'token-1', 'expires_in' => 3600]);
    }

    private function request(): PaymentGatewayRequest
    {
        return new PaymentGatewayRequest(
            orderId: 5,
            orderNumber: 'FM-PayPalTest0000001',
            amountMinor: 4500,
            currency: 'USD',
            returnUrl: 'https://marketplace.test/account/orders',
            cancelUrl: 'https://marketplace.test/cart',
            idempotencyKey: 'checkout-idem-key-1',
        );
    }

    // ----------------------------------------------------------------
    // Adapter identity + configuration posture
    // ----------------------------------------------------------------

    public function testProviderIdIsPayPal(): void
    {
        $this->assertSame('paypal', $this->gateway->provider());
    }

    public function testTheRestCurrencyListExcludesIdr(): void
    {
        $this->assertNotContains('IDR', PayPalPaymentGateway::REST_CURRENCIES);
        $this->assertContains('USD', PayPalPaymentGateway::REST_CURRENCIES);
    }

    public function testUnconfiguredEnvironmentFailsClosed(): void
    {
        $environment = new PayPalEnvironment(self::BASE, '', 'client-secret-test', 'webhook-id-test');

        $this->expectException(GatewayUnavailable::class);
        $this->expectExceptionMessage('payment.paypal.clientId');

        $environment->assertConfigured();
    }

    // ----------------------------------------------------------------
    // PAY-002: createPayment (Orders v2)
    // ----------------------------------------------------------------

    public function testCreatePaymentPostsServerVerifiedAmountAndCurrency(): void
    {
        $this->queueToken();
        $this->transport->queueJson(201, [
            'id'     => 'PAYID-TEST-123',
            'status' => 'CREATED',
            'links'  => [
                ['rel' => 'self', 'href' => 'https://api-m.sandbox.paypal.com/v2/checkout/orders/PAYID-TEST-123'],
                ['rel' => 'approve', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=PAYID-TEST-123'],
            ],
        ]);

        $result = $this->gateway->createPayment($this->request());

        $this->assertSame('PAYID-TEST-123', $result->reference);
        $this->assertSame('https://www.sandbox.paypal.com/checkoutnow?token=PAYID-TEST-123', $result->redirectUrl);
        $this->assertSame('CREATED', $result->rawStatus);

        // Request contract: OAuth token call first, then the order create.
        $this->assertSame(2, $this->transport->callCount());

        $tokenRequest = $this->transport->requests()[0];
        $this->assertSame('POST', $tokenRequest['method']);
        $this->assertSame(self::BASE . '/v1/oauth2/token', $tokenRequest['url']);
        $this->assertSame('grant_type=client_credentials', $tokenRequest['body']);
        $this->assertSame('Basic ' . base64_encode('client-id-test:client-secret-test'), $tokenRequest['headers']['Authorization']);
        $this->assertSame('application/x-www-form-urlencoded', $tokenRequest['headers']['Content-Type']);

        $createRequest = $this->transport->requests()[1];
        $this->assertSame('POST', $createRequest['method']);
        $this->assertSame(self::BASE . '/v2/checkout/orders', $createRequest['url']);
        $this->assertSame('Bearer token-1', $createRequest['headers']['Authorization']);
        $this->assertSame('checkout-idem-key-1', $createRequest['headers']['PayPal-Request-Id']);

        $body = $this->transport->requestBody(1);

        $this->assertSame('CAPTURE', $body['intent']);
        $this->assertSame('FM-PayPalTest0000001', $body['purchase_units'][0]['custom_id']);
        $this->assertSame('5', $body['purchase_units'][0]['reference_id']);
        $this->assertSame('USD', $body['purchase_units'][0]['amount']['currency_code']);
        $this->assertSame(Money::fromMinor(4500, 'USD')->toDecimalString(), $body['purchase_units'][0]['amount']['value']);
        $this->assertSame('45.00', $body['purchase_units'][0]['amount']['value']);
    }

    public function testCreatePaymentRefusesIdrBeforeAnyProviderCall(): void
    {
        // IDR is NOT on PayPal's official REST currency list — the gate
        // fires BEFORE the transport is ever consulted (call count 0).
        $this->expectException(UnsupportedCurrency::class);
        $this->expectExceptionMessage('IDR');

        try {
            $this->gateway->createPayment(new PaymentGatewayRequest(
                orderId: 5,
                orderNumber: 'FM-PayPalIdr00000001',
                amountMinor: 150000,
                currency: 'IDR',
                returnUrl: 'https://marketplace.test/account/orders',
                cancelUrl: null,
                idempotencyKey: 'checkout-idem-key-idr',
            ));
        } finally {
            $this->assertSame(0, $this->transport->callCount(), 'No provider I/O for a currency PayPal cannot process.');
        }
    }

    public function testCreatePaymentTransportFailureFailsClosedAsGatewayUnavailable(): void
    {
        $this->queueToken();
        $this->transport->queueFailure();

        $this->expectException(GatewayUnavailable::class);

        $this->gateway->createPayment($this->request());
    }

    // ----------------------------------------------------------------
    // OAuth token caching
    // ----------------------------------------------------------------

    public function testBearerTokenIsCachedWithinItsExpiryWindow(): void
    {
        // ONE token response: two API calls must share it (the second
        // create would re-fetch if the token were not cached).
        $this->queueToken();

        $this->transport->queueJson(201, ['id' => 'ORDER-1', 'status' => 'CREATED', 'links' => []]);
        $this->transport->queueJson(201, ['id' => 'ORDER-2', 'status' => 'CREATED', 'links' => []]);

        $this->gateway->createPayment($this->request());
        $this->gateway->createPayment(new PaymentGatewayRequest(
            orderId: 6,
            orderNumber: 'FM-PayPalTest0000002',
            amountMinor: 100,
            currency: 'USD',
            returnUrl: 'https://marketplace.test/account/orders',
            cancelUrl: null,
            idempotencyKey: 'checkout-idem-key-2',
        ));

        // 3 calls total: 1 token + 2 order creates (token reused).
        $this->assertSame(3, $this->transport->callCount());
        $this->assertSame('Bearer token-1', $this->transport->header(1, 'Authorization'));
        $this->assertSame('Bearer token-1', $this->transport->header(2, 'Authorization'));
    }

    public function testExpiredTokenIsRefreshedOnTheNextCall(): void
    {
        $this->queueToken();
        $this->transport->queueJson(201, ['id' => 'ORDER-1', 'status' => 'CREATED', 'links' => []]);

        $this->gateway->createPayment($this->request());

        // expires_in 3600 with a 60s margin -> advance past 3540s.
        $this->clock->advance(3600);

        $this->queueToken();
        $this->transport->queueJson(201, ['id' => 'ORDER-2', 'status' => 'CREATED', 'links' => []]);

        $this->gateway->createPayment(new PaymentGatewayRequest(
            orderId: 6,
            orderNumber: 'FM-PayPalTest0000002',
            amountMinor: 100,
            currency: 'USD',
            returnUrl: 'https://marketplace.test/account/orders',
            cancelUrl: null,
            idempotencyKey: 'checkout-idem-key-2',
        ));

        $this->assertSame(4, $this->transport->callCount(), 'token re-fetched after expiry');
        $this->assertSame(self::BASE . '/v1/oauth2/token', $this->transport->url(2));
        $this->assertSame('Bearer token-1', $this->transport->header(3, 'Authorization'));
    }

    // ----------------------------------------------------------------
    // PAY-006: statusFor (order status inquiry)
    // ----------------------------------------------------------------

    public function testStatusForCompletedOrderMapsSucceededWithCaptureIdAndAmount(): void
    {
        $this->queueToken();
        $this->transport->queueJson(200, [
            'id'     => 'ORDER-COMPLETE',
            'status' => 'COMPLETED',
            'purchase_units' => [
                [
                    'amount' => ['currency_code' => 'USD', 'value' => '45.00'],
                    'payments' => [
                        'captures' => [
                            [
                                'id'     => 'CAPTURE-9',
                                'status' => 'COMPLETED',
                                'amount' => ['currency_code' => 'USD', 'value' => '45.00'],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $status = $this->gateway->statusFor('ORDER-COMPLETE');

        $this->assertSame('succeeded', $status->status);
        $this->assertSame('CAPTURE-9', $status->providerTxnId);
        $this->assertSame(4500, $status->amountMinor);
        $this->assertSame('USD', $status->currency);

        $this->assertSame('GET', $this->transport->requests()[1]['method']);
        $this->assertSame(self::BASE . '/v2/checkout/orders/ORDER-COMPLETE', $this->transport->requests()[1]['url']);
    }

    public function testStatusForPendingStatesMapPending(): void
    {
        $this->queueToken();
        $this->transport->queueJson(200, [
            'id' => 'ORDER-CREATED', 'status' => 'CREATED',
            'purchase_units' => [['amount' => ['currency_code' => 'USD', 'value' => '45.00']]],
        ]);

        $status = $this->gateway->statusFor('ORDER-CREATED');

        $this->assertSame('pending', $status->status);
        $this->assertSame(4500, $status->amountMinor);
    }

    public function testStatusForUnknownReferenceAnswersNull(): void
    {
        $this->queueToken();
        $this->transport->queue(new PayPalHttpResponse(404, '{"name":"RESOURCE_NOT_FOUND"}'));

        $this->assertNull($this->gateway->statusFor('ORDER-MISSING'));
    }

    public function testStatusForProviderErrorFailsClosed(): void
    {
        $this->queueToken();
        $this->transport->queue(new PayPalHttpResponse(500, '{"name":"INTERNAL_ERROR"}'));

        $this->expectException(GatewayUnavailable::class);

        $this->gateway->statusFor('ORDER-ERR');
    }

    // ----------------------------------------------------------------
    // PAY-007: refund (captures refund)
    // ----------------------------------------------------------------

    public function testRefundPostsAgainstTheCaptureIdWithServerAmount(): void
    {
        $this->queueToken();
        $this->transport->queueJson(201, [
            'id'     => 'REFUND-1',
            'status' => 'COMPLETED',
        ]);

        $result = $this->gateway->refund(new RefundGatewayRequest(
            providerTxnId: 'CAPTURE-9',
            amountMinor: 4500,
            currency: 'USD',
            reason: 'owner-approved refund',
            refundRef: 'RF-00000000000000000000A1',
            providerRequestId: 'refund-RF-00000000000000000000A1',
        ));

        $this->assertSame('REFUND-1', $result->refundId);
        $this->assertSame('processed', $result->status);
        $this->assertSame('COMPLETED', $result->rawStatus);

        $refundRequest = $this->transport->requests()[1];
        $this->assertSame('POST', $refundRequest['method']);
        $this->assertSame(self::BASE . '/v2/payments/captures/CAPTURE-9/refund', $refundRequest['url']);

        $body = $this->transport->requestBody(1);
        $this->assertSame('USD', $body['amount']['currency_code']);
        $this->assertSame('45.00', $body['amount']['value']);
        $this->assertSame('owner-approved refund', $body['note_to_payer']);
    }

    public function testRefundPendingMapsApproved(): void
    {
        $this->queueToken();
        $this->transport->queueJson(201, ['id' => 'REFUND-2', 'status' => 'PENDING']);

        $result = $this->gateway->refund(new RefundGatewayRequest('CAPTURE-9', 1000, 'USD', '', 'RF-00000000000000000000A2', 'refund-RF-00000000000000000000A2'));

        $this->assertSame('approved', $result->status);
    }

    public function testRefundRefusesIdrCurrency(): void
    {
        $this->expectException(UnsupportedCurrency::class);

        $this->gateway->refund(new RefundGatewayRequest('CAPTURE-9', 1000, 'IDR', '', 'RF-00000000000000000000A3', 'refund-RF-00000000000000000000A3'));
    }

    // ----------------------------------------------------------------
    // PAY-003: verifyWebhook (official verification service)
    // ----------------------------------------------------------------

    /**
     * @return array{rawBody: string, headers: array<string, string>}
     */
    private function webhook(array $resource = [], string $eventType = 'PAYMENT.CAPTURE.COMPLETED'): array
    {
        $resource += [
            'id'        => 'CAPTURE-WH-1',
            'status'    => 'COMPLETED',
            'amount'    => ['currency_code' => 'USD', 'value' => '45.00'],
            'custom_id' => 'FM-PayPalTest0000001',
        ];

        $event = [
            'id'         => 'WH-EVENT-1',
            'event_type' => $eventType,
            'resource'   => $resource,
        ];

        return [
            'rawBody' => (string) json_encode($event, JSON_UNESCAPED_SLASHES),
            'headers' => [
                'PayPal-Auth-Algo'        => 'SHA256withRSA',
                'PayPal-Cert-Url'         => 'https://cert.paypal.com/cert',
                'PayPal-Transmission-Id'  => 'trans-1',
                'PayPal-Transmission-Sig' => 'sig-1',
                'PayPal-Transmission-Time' => '2026-12-22T00:00:00Z',
            ],
        ];
    }

    public function testVerifyWebhookSendsTheOfficialVerificationRequestAndMapsSuccess(): void
    {
        $this->queueToken();
        $this->transport->queueJson(200, ['verification_status' => 'SUCCESS']);

        $webhook = $this->webhook();
        $event   = $this->gateway->verifyWebhook(new IncomingWebhook(
            'paypal',
            $webhook['headers'],
            $webhook['rawBody'],
        ));

        $this->assertSame('WH-EVENT-1', $event->providerEventId);
        $this->assertSame('CAPTURE-WH-1', $event->providerTxnId);
        $this->assertSame('payment_succeeded', $event->eventKind);
        $this->assertSame(4500, $event->amountMinor);
        $this->assertSame('USD', $event->currency);
        $this->assertSame('FM-PayPalTest0000001', $event->orderReference);

        // The verification request contract (official service).
        $verifyRequest = $this->transport->requests()[1];
        $this->assertSame('POST', $verifyRequest['method']);
        $this->assertSame(self::BASE . '/v1/notifications/verify-webhook-signature', $verifyRequest['url']);

        $body = $this->transport->requestBody(1);
        $this->assertSame('SHA256withRSA', $body['auth_algo']);
        $this->assertSame('https://cert.paypal.com/cert', $body['cert_url']);
        $this->assertSame('trans-1', $body['transmission_id']);
        $this->assertSame('sig-1', $body['transmission_sig']);
        $this->assertSame('2026-12-22T00:00:00Z', $body['transmission_time']);
        $this->assertSame('webhook-id-test', $body['webhook_id']);
        $this->assertSame('WH-EVENT-1', $body['webhook_event']['id']);
        $this->assertSame('FM-PayPalTest0000001', $body['webhook_event']['resource']['custom_id']);
    }

    public function testRedactedPayloadNeverCarriesUnwhitelistedProviderFields(): void
    {
        $this->queueToken();
        $this->transport->queueJson(200, ['verification_status' => 'SUCCESS']);

        $webhook = $this->webhook([
            'payer_info' => ['email' => 'payer@example.com', 'phone' => '+1-555-0100'],
            'shipping'  => ['address' => ['line1' => 'secret street 1']],
        ]);

        $event = $this->gateway->verifyWebhook(new IncomingWebhook('paypal', $webhook['headers'], $webhook['rawBody']));

        $redacted = (string) $event->rawRedactedPayload;

        $this->assertStringNotContainsString('payer@example.com', $redacted);
        $this->assertStringNotContainsString('secret street', $redacted);
        $this->assertStringNotContainsString('phone', $redacted);
        $this->assertStringContainsString('CAPTURE-WH-1', $redacted);
        $this->assertStringContainsString('"custom_id":"FM-PayPalTest0000001"', $redacted);
    }

    public function testFailureVerdictIsARejectedSignature(): void
    {
        $this->queueToken();
        $this->transport->queueJson(200, ['verification_status' => 'FAILURE']);

        $webhook = $this->webhook();

        $this->expectException(WebhookSignatureInvalid::class);

        $this->gateway->verifyWebhook(new IncomingWebhook('paypal', $webhook['headers'], $webhook['rawBody']));
    }

    public function testMissingTransmissionHeaderIsARejectedSignatureBeforeAnyProviderCall(): void
    {
        $webhook = $this->webhook();

        unset($webhook['headers']['PayPal-Transmission-Sig']);

        $this->expectException(WebhookSignatureInvalid::class);

        $this->gateway->verifyWebhook(new IncomingWebhook('paypal', $webhook['headers'], $webhook['rawBody']));

        // Header floor fires BEFORE the transport (0 calls) — nothing
        // reaches PayPal with incomplete signature material.
        $this->assertSame(0, $this->transport->callCount());
    }

    public function testMalformedBodyIsARejectedSignature(): void
    {
        $webhook = $this->webhook();

        $this->expectException(WebhookSignatureInvalid::class);

        $this->gateway->verifyWebhook(new IncomingWebhook('paypal', $webhook['headers'], 'not-json{'));
    }

    public function testDeniedCaptureMapsPaymentFailedAndRefundedMapsRefundProcessed(): void
    {
        $this->queueToken();
        $this->transport->queueJson(200, ['verification_status' => 'SUCCESS']);

        $denied = $this->webhook([], 'PAYMENT.CAPTURE.DENIED');

        $event = $this->gateway->verifyWebhook(new IncomingWebhook('paypal', $denied['headers'], $denied['rawBody']));
        $this->assertSame('payment_failed', $event->eventKind);

        // Same oauth instance: the token is still cached, so only the
        // second verify call goes to the transport.
        $this->transport->queueJson(200, ['verification_status' => 'SUCCESS']);

        $refunded = $this->webhook([], 'PAYMENT.CAPTURE.REFUNDED');

        $event = $this->gateway->verifyWebhook(new IncomingWebhook('paypal', $refunded['headers'], $refunded['rawBody']));
        $this->assertSame('refund_processed', $event->eventKind);
    }

    public function testUnknownEventTypeRidesAlongRecordedOnly(): void
    {
        $this->queueToken();
        $this->transport->queueJson(200, ['verification_status' => 'SUCCESS']);

        $webhook = $this->webhook([], 'CUSTOMS.BORDER.COMPLETED');

        $event = $this->gateway->verifyWebhook(new IncomingWebhook('paypal', $webhook['headers'], $webhook['rawBody']));

        // Unknown kinds keep the raw provider event_type — ProcessWebhook
        // records them with NO state change (documented no-op arm).
        $this->assertSame('CUSTOMS.BORDER.COMPLETED', $event->eventKind);
    }

    public function testResourceWithoutOrderAnchorIsRejected(): void
    {
        $this->queueToken();
        $this->transport->queueJson(200, ['verification_status' => 'SUCCESS']);

        // No custom_id -> no order anchor -> malformed (never guessed).
        $webhook = $this->webhook();
        $webhook['rawBody'] = (string) json_encode([
            'id'         => 'WH-EVENT-2',
            'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
            'resource'   => [
                'id'     => 'CAPTURE-WH-2',
                'amount' => ['currency_code' => 'USD', 'value' => '45.00'],
            ],
        ], JSON_UNESCAPED_SLASHES);

        $this->expectException(WebhookSignatureInvalid::class);

        $this->gateway->verifyWebhook(new IncomingWebhook('paypal', $webhook['headers'], $webhook['rawBody']));
    }

    // ----------------------------------------------------------------
    // PAY-005 (wave 4): server-side capture (Orders v2)
    // ----------------------------------------------------------------

    /** PAY-005: capture posts the approved order with a stable idempotency key. */
    public function testCapturePostsTheCaptureEndpointWithTheStableRequestKeyAndMapsCompleted(): void
    {
        $this->queueToken();
        $this->transport->queueJson(201, [
            'id'     => 'PAYID-CAP-9',
            'status' => 'COMPLETED',
            'purchase_units' => [
                [
                    'reference_id' => '5',
                    'custom_id'    => 'FM-PayPalTest0000001',
                    'payments'    => [
                        'captures' => [
                            [
                                'id'     => 'CAPTURE-XYZ789',
                                'status' => 'COMPLETED',
                                'amount' => ['currency_code' => 'USD', 'value' => '45.00'],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $status = $this->gateway->capture('PAYID-CAP-9', 'checkout-idem-key-1');

        $this->assertSame('succeeded', $status->status);
        $this->assertSame('CAPTURE-XYZ789', $status->providerTxnId);
        $this->assertSame(4500, $status->amountMinor);
        $this->assertSame('USD', $status->currency);

        // Request #0 = the oauth token; request #1 = the capture POST.
        $capture = $this->transport->requests()[1];

        $this->assertSame('POST', $capture['method']);
        $this->assertSame(self::BASE . '/v2/checkout/orders/PAYID-CAP-9/capture', $capture['url']);
        $this->assertSame('checkout-idem-key-1', $capture['headers']['PayPal-Request-Id'] ?? '');
        $this->assertSame('', $capture['body']);
    }

    /** A declined capture (e.g. INSTRUMENT_DECLINED) maps to 'failed'. */
    public function testCaptureMapsDeclinedToFailed(): void
    {
        $this->queueToken();
        $this->transport->queueJson(201, [
            'id'     => 'PAYID-CAP-10',
            'status' => 'DECLINED',
            'purchase_units' => [
                [
                    'payments' => [
                        'captures' => [
                            [
                                'id'     => 'CAPTURE-DECLINED',
                                'status' => 'DECLINED',
                                'amount' => ['currency_code' => 'USD', 'value' => '45.00'],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $status = $this->gateway->capture('PAYID-CAP-10', 'checkout-idem-key-2');

        $this->assertSame('failed', $status->status);
        $this->assertSame('CAPTURE-DECLINED', $status->providerTxnId);
        $this->assertSame(4500, $status->amountMinor);
    }

    /** HTTP 422 (e.g. ORDER_NOT_APPROVED — buyer returned without approving) fails closed. */
    public function testCaptureOnAnUnapprovedOrderFailsClosed(): void
    {
        $this->queueToken();
        $this->transport->queueJson(422, [
            'name'    => 'UNPROCESSABLE_ENTITY',
            'message' => 'The requested action could not be performed',
            'details' => [['issue' => 'ORDER_NOT_APPROVED']],
        ]);

        $this->expectException(GatewayUnavailable::class);

        $this->gateway->capture('PAYID-CAP-11', 'checkout-idem-key-3');
    }

    /** A capture response without a capture resource fails closed (never guessed). */
    public function testCaptureResponseWithoutCaptureFailsClosed(): void
    {
        $this->queueToken();
        $this->transport->queueJson(201, [
            'id'     => 'PAYID-CAP-12',
            'status' => 'COMPLETED',
        ]);

        $this->expectException(GatewayUnavailable::class);

        $this->gateway->capture('PAYID-CAP-12', 'checkout-idem-key-4');
    }

    // ----------------------------------------------------------------
    // P1-RF-02 (financial P1 follow-up, Batch B): refund operation
    // identity — the operation-specific idempotency key, the custom_id
    // correlation field, and the explicit refund-event identity fields.
    // ----------------------------------------------------------------

    /**
     * The refund request carries the OPERATION identity in both the
     * PayPal-Request-Id header and the documented custom_id correlation
     * field — never "{captureId}+{amount}".
     */
    public function testRefundSendsTheOperationSpecificIdempotencyKeyAndCustomId(): void
    {
        $this->queueToken();
        $this->transport->queueJson(201, [
            'id'        => 'REFUND-ID-1',
            'status'    => 'COMPLETED',
            'custom_id' => 'RF-00000000000000000000K1',
        ]);

        $result = $this->gateway->refund(new RefundGatewayRequest(
            providerTxnId: 'CAPTURE-9',
            amountMinor: 1000,
            currency: 'USD',
            reason: 'first partial',
            refundRef: 'RF-00000000000000000000K1',
            providerRequestId: RefundGatewayRequest::deriveProviderRequestId('RF-00000000000000000000K1'),
        ));

        $this->assertSame('REFUND-ID-1', $result->refundId, 'The returned refund resource ID is the MOVEMENT id, distinct from the capture id.');

        $refundRequest = $this->transport->requests()[1];

        $this->assertSame(
            'refund-RF-00000000000000000000K1',
            $refundRequest['headers']['PayPal-Request-Id'] ?? '',
            'PayPal-Request-Id is the operation identity (refundRef-derived), NOT capture-id + amount.',
        );

        $body = $this->transport->requestBody(1);
        $this->assertSame('RF-00000000000000000000K1', $body['custom_id'] ?? '', 'The stable marketplace refund reference rides the documented custom_id correlation field.');
        $this->assertSame('10.00', $body['amount']['value']);
    }

    /** Two DISTINCT same-amount operations for one capture send DIFFERENT keys + custom_ids. */
    public function testTwoDistinctSameAmountRefundOperationsNeverShareTheProviderKey(): void
    {
        $this->queueToken();
        $this->transport->queueJson(201, ['id' => 'REFUND-ID-A', 'status' => 'COMPLETED']);
        // The OAuth token stays cached on the shared gateway instance for
        // its TTL — the second refund call rides the same token.
        $this->transport->queueJson(201, ['id' => 'REFUND-ID-B', 'status' => 'COMPLETED']);

        $a = 'RF-00000000000000000000KA';
        $b = 'RF-00000000000000000000KB';

        $this->gateway->refund(new RefundGatewayRequest('CAPTURE-9', 1000, 'USD', 'a', $a, RefundGatewayRequest::deriveProviderRequestId($a)));
        $this->gateway->refund(new RefundGatewayRequest('CAPTURE-9', 1000, 'USD', 'b', $b, RefundGatewayRequest::deriveProviderRequestId($b)));

        $first  = $this->transport->requests()[1];
        $second = $this->transport->requests()[2];

        $this->assertNotSame(
            $first['headers']['PayPal-Request-Id'] ?? '',
            $second['headers']['PayPal-Request-Id'] ?? '',
            'Same capture + same amount, DISTINCT operations: the provider keys MUST differ.',
        );

        $this->assertNotSame($this->transport->requestBody(1)['custom_id'], $this->transport->requestBody(2)['custom_id']);
    }

    /**
     * A refund webhook's resource is the REFUND movement: its id is the
     * provider refund id, the original capture rides the up link, and
     * custom_id carries the marketplace refund reference — three SEPARATE
     * identities in the verified-event DTO.
     */
    public function testRefundedWebhookParsingPreservesRefundIdCaptureIdAndCustomIdSeparately(): void
    {
        $this->queueToken();
        $this->transport->queueJson(200, ['verification_status' => 'SUCCESS']);

        $refunded = $this->webhook([
            'id'        => 'REFUND-ID-WH-1',
            'status'    => 'COMPLETED',
            'amount'    => ['currency_code' => 'USD', 'value' => '10.00'],
            'custom_id' => 'RF-00000000000000000000W1',
            'links'     => [
                ['rel' => 'self', 'href' => 'https://api-m.sandbox.paypal.com/v2/payments/refunds/REFUND-ID-WH-1'],
                ['rel' => 'up', 'href' => 'https://api-m.sandbox.paypal.com/v2/payments/captures/CAPTURE-WH-ORIGINAL'],
            ],
        ], 'PAYMENT.CAPTURE.REFUNDED');

        $event = $this->gateway->verifyWebhook(new IncomingWebhook('paypal', $refunded['headers'], $refunded['rawBody']));

        $this->assertSame('refund_processed', $event->eventKind);
        $this->assertSame('REFUND-ID-WH-1', $event->providerRefundId, 'The refund MOVEMENT id is its own field.');
        $this->assertSame('CAPTURE-WH-ORIGINAL', $event->providerCaptureId, 'The original capture resolves from the refund resource up link.');
        $this->assertSame('RF-00000000000000000000W1', $event->customId, 'custom_id survives as the marketplace operation reference.');
        $this->assertNotSame($event->providerRefundId, $event->providerCaptureId, 'Refund movement and original capture are NEVER one ambiguous field.');
        $this->assertSame('WH-EVENT-1', $event->providerEventId);
        $this->assertSame(1000, $event->amountMinor);
        $this->assertSame('USD', $event->currency);
    }

    /** A refund webhook WITHOUT custom_id and WITHOUT an up link fails correlation identity — never amount-matching. */
    public function testRefundedWebhookWithoutCustomIdCarriesNoCorrelationIdentity(): void
    {
        $this->queueToken();
        $this->transport->queueJson(200, ['verification_status' => 'SUCCESS']);

        $refunded = $this->webhook([
            'id'        => 'REFUND-ID-WH-2',
            'status'    => 'COMPLETED',
            'amount'    => ['currency_code' => 'USD', 'value' => '10.00'],
            'custom_id' => '', // the provider resource carries NO custom correlation
        ], 'PAYMENT.CAPTURE.REFUNDED');

        $event = $this->gateway->verifyWebhook(new IncomingWebhook('paypal', $refunded['headers'], $refunded['rawBody']));

        $this->assertNull($event->customId, 'A missing custom_id is NULL — the lane resolves it through the refund-resource lookup, never by amount.');
        $this->assertSame('REFUND-ID-WH-2', $event->providerRefundId);
    }

    /** Payment events keep the capture-id meaning of providerTxnId — UNCHANGED behavior. */
    public function testPaymentSucceededWebhookKeepsItsCaptureIdentityUnchanged(): void
    {
        $this->queueToken();
        $this->transport->queueJson(200, ['verification_status' => 'SUCCESS']);

        $succeeded = $this->webhook([], 'PAYMENT.CAPTURE.COMPLETED');

        $event = $this->gateway->verifyWebhook(new IncomingWebhook('paypal', $succeeded['headers'], $succeeded['rawBody']));

        $this->assertSame('CAPTURE-WH-1', $event->providerTxnId);
        $this->assertNull($event->providerRefundId);
        $this->assertNull($event->providerCaptureId);
        $this->assertNull($event->customId);
        $this->assertSame('FM-PayPalTest0000001', $event->orderReference);
    }

    /**
     * The refund-resource lookup (GET /v2/payments/refunds/{id}) recovers
     * the custom_id + original capture when the webhook omits them, and
     * carries the provider's refund STATUS (P1-RF-02 follow-up): a
     * COMPLETED movement maps 'processed'.
     */
    public function testRefundResourceLookupResolvesCustomIdAndTheOriginalCapture(): void
    {
        $this->queueToken();
        $this->transport->queueJson(200, [
            'id'        => 'REFUND-ID-LK-1',
            'status'    => 'COMPLETED',
            'amount'    => ['currency_code' => 'USD', 'value' => '10.00'],
            'custom_id' => 'RF-00000000000000000000L1',
            'links'     => [
                ['rel' => 'self', 'href' => 'https://api-m.sandbox.paypal.com/v2/payments/refunds/REFUND-ID-LK-1'],
                ['rel' => 'up', 'href' => 'https://api-m.sandbox.paypal.com/v2/payments/captures/CAPTURE-LK-ORIGINAL'],
            ],
        ]);

        $resource = $this->gateway->refundResource('REFUND-ID-LK-1');

        $this->assertNotNull($resource);
        $this->assertSame('REFUND-ID-LK-1', $resource->refundId);
        $this->assertSame('RF-00000000000000000000L1', $resource->customId);
        $this->assertSame('CAPTURE-LK-ORIGINAL', $resource->captureId);
        $this->assertSame(1000, $resource->amountMinor);
        $this->assertSame('USD', $resource->currency);
        $this->assertSame('processed', $resource->status, 'A COMPLETED provider movement maps the processed vocabulary.');
        $this->assertSame('COMPLETED', $resource->rawStatus);

        $request = $this->transport->requests()[1];
        $this->assertSame('GET', $request['method']);
        $this->assertSame(self::BASE . '/v2/payments/refunds/REFUND-ID-LK-1', $request['url']);
    }

    /** An unknown provider refund id resolves to NULL (no guessing, no error spam). */
    public function testRefundResourceLookupForAnUnknownRefundIdIsNull(): void
    {
        $this->queueToken();
        $this->transport->queue(new PayPalHttpResponse(404, '{"name":"RESOURCE_NOT_FOUND"}'));

        $this->assertNull($this->gateway->refundResource('REFUND-ID-GONE'));
    }

    // ----------------------------------------------------------------
    // P2-RR-09 — the up link: the ONLY authoritative original-capture
    // identity on a refund resource (documented-shape parsing)
    // ----------------------------------------------------------------

    /** @param list<array<string, mixed>> $links */
    private function queueRefundResourceBodyWithLinks(array $links, string $movementId = 'REFUND-ID-CAP'): void
    {
        $this->queueToken();
        $this->transport->queueJson(200, [
            'id'        => $movementId,
            'status'    => 'COMPLETED',
            'amount'    => ['currency_code' => 'USD', 'value' => '10.00'],
            'custom_id' => 'RF-00000000000000000000CA',
            'links'     => $links,
        ]);
    }

    /** A well-formed `up` relationship parses the EXACT expected capture id on the CONFIGURED origin (sandbox and live tested independently). */
    public function testAWellFormedUpLinkParsesTheExactCaptureId(): void
    {
        foreach (['https://api-m.sandbox.paypal.com', 'https://api-m.paypal.com'] as $configuredOrigin) {
            $this->setUp();
            $this->gateway = $this->gatewayWithBase($configuredOrigin);

            $this->queueRefundResourceBodyWithLinks([
                ['rel' => 'self', 'href' => $configuredOrigin . '/v2/payments/refunds/REFUND-ID-CAP'],
                ['rel' => 'up', 'href' => $configuredOrigin . '/v2/payments/captures/2GG279541U471931P'],
            ]);

            $resource = $this->gateway->refundResource('REFUND-ID-CAP');

            $this->assertNotNull($resource, $configuredOrigin);
            $this->assertSame('2GG279541U471931P', $resource->captureId, $configuredOrigin . ': the documented up-link shape on the CONFIGURED origin parses the exact capture id.');
            $this->assertSame(2, $this->transport->callCount(), 'Only the token + refund-resource GET were issued.');
            $this->assertSame($configuredOrigin . '/v2/payments/refunds/REFUND-ID-CAP', $this->transport->url(1), 'The up-link href is never fetched.');
        }
    }

    /** Host case and the explicit default :443 port normalize to the same HTTPS origin. */
    public function testTheConfiguredOriginNormalizationAcceptsTheExplicitDefaultPortAndHostCase(): void
    {
        $this->queueRefundResourceBodyWithLinks([
            ['rel' => 'up', 'href' => 'https://API-M.SANDBOX.PAYPAL.COM:443/v2/payments/captures/CAP-NORM-1'],
        ]);

        $resource = $this->gateway->refundResource('REFUND-ID-CAP');

        $this->assertNotNull($resource);
        $this->assertSame('CAP-NORM-1', $resource->captureId, 'Host case + the explicit default :443 port are the same HTTPS origin.');
    }

    /** A missing `up` relationship produces captureId = null — never a guessed value. */
    public function testAMissingUpRelationshipProducesANullCaptureId(): void
    {
        $this->queueRefundResourceBodyWithLinks([
            ['rel' => 'self', 'href' => 'https://api-m.paypal.com/v2/payments/refunds/REFUND-ID-CAP'],
        ]);

        $resource = $this->gateway->refundResource('REFUND-ID-CAP');

        $this->assertNotNull($resource);
        $this->assertNull($resource->captureId, 'No up link — no capture identity, never a guess.');
    }

    /** An empty/blank `up` href produces the null/invalid posture. */
    public function testABlankUpLinkHrefProducesANullCaptureId(): void
    {
        foreach (['', '   '] as $blank) {
            $this->setUp();

            $this->queueRefundResourceBodyWithLinks([
                ['rel' => 'up', 'href' => $blank],
                ['rel' => 'up', 'href' => ''],
            ]);

            $resource = $this->gateway->refundResource('REFUND-ID-CAP');

            $this->assertNotNull($resource, $blank);
            $this->assertNull($resource->captureId, sprintf('href "%s" is not an authoritative capture identity.', $blank));
        }
    }

    /**
     * A MALFORMED path never yields its trailing segment as a capture id —
     * the refunds-path "…/refunds/{id}/up" trap answers null, not "up"
     * and not the refund id. Every case stays on the configured sandbox
     * origin so the PATH (not the origin) is what refuses it.
     */
    public function testAMalformedUpLinkPathProducesANullCaptureIdNeverATrailingToken(): void
    {
        foreach ([
            'https://api-m.sandbox.paypal.com/v2/payments/refunds/REFUND-ID-CAP/up',
            'https://api-m.sandbox.paypal.com/v2/payments/captures/CAP-1/captures/CAP-2',
            'https://api-m.sandbox.paypal.com/v2/payments/captures/',
            'https://api-m.sandbox.paypal.com/v2/payments/captures/CAP-TRAILING/',
            'https://api-m.sandbox.paypal.com/v2/payments/captures/CAP-1/..',
            'v2/payments/captures/CAPTURE-9',
            '/v2/payments/captures/CAPTURE-REL',
        ] as $href) {
            $this->setUp();

            $this->queueRefundResourceBodyWithLinks([
                ['rel' => 'up', 'href' => $href],
            ]);

            $resource = $this->gateway->refundResource('REFUND-ID-CAP');

            $this->assertNotNull($resource, $href);
            $this->assertNull($resource->captureId, sprintf('href "%s" is not the documented captures-resource shape — never a capture id.', $href));
        }
    }

    /**
     * A FOREIGN host on the up link is rejected: the documented shape is
     * the captures resource path on the CONFIGURED PayPal API origin, and no
     * arbitrary URL supplied in a resource payload is ever trusted or
     * fetched. The live PayPal origin is foreign to a sandbox-configured
     * adapter — no environment crossover is accepted.
     */
    public function testAForeignUpLinkHostIsRejected(): void
    {
        foreach ([
            'https://evil.example.com/v2/payments/captures/CAPTURE-9',
            'https://notpaypal.com/v2/payments/captures/CAPTURE-9',
            'https://paypal.com.evil.example.com/v2/payments/captures/CAPTURE-9',
            'https://api-m.paypal.com/v2/payments/captures/CAPTURE-LIVE-CROSSOVER',
        ] as $href) {
            $this->setUp();

            $this->queueRefundResourceBodyWithLinks([
                ['rel' => 'up', 'href' => $href],
            ]);

            $resource = $this->gateway->refundResource('REFUND-ID-CAP');

            $this->assertNotNull($resource, $href);
            $this->assertNull($resource->captureId, sprintf('href "%s" is a foreign host — never an authoritative capture identity.', $href));
        }
    }

    /** The full P2-FIN-RR-11 must-return-null matrix — every untrusted `up` link shape. */
    public function testUntrustedUpLinkShapesProduceANullCaptureId(): void
    {
        foreach ([
            // relative shapes
            '/v2/payments/captures/CAP-REL',
            'v2/payments/captures/CAP-REL',
            '//api-m.sandbox.paypal.com/v2/payments/captures/CAP-PROTO',
            'v2/payments/captures/CAP-REL?x=1#f',
            // scheme downgrade / non-HTTPS
            'http://api-m.sandbox.paypal.com/v2/payments/captures/CAP-HTTP',
            'ftp://api-m.sandbox.paypal.com/v2/payments/captures/CAP-FTP',
            // foreign origin + environment crossover
            'https://evil.example.com/v2/payments/captures/CAP-FOREIGN',
            'https://api-m.paypal.com/v2/payments/captures/CAP-LIVE-CROSSOVER',
            'https://api-m.sandbox.paypal.com.evil.example/v2/payments/captures/CAP-SUFFIX',
            'https://api-m.sandbox.paypal.com@evil.example/v2/payments/captures/CAP-AT',
            'https://evil@api-m.sandbox.paypal.com/v2/payments/captures/CAP-USERINFO',
            // non-default port
            'https://api-m.sandbox.paypal.com:8443/v2/payments/captures/CAP-PORT',
            // query / fragment
            'https://api-m.sandbox.paypal.com/v2/payments/captures/CAP-QUERY?x=1',
            'https://api-m.sandbox.paypal.com/v2/payments/captures/CAP-FRAGMENT#f',
            // malformed path
            'https://api-m.sandbox.paypal.com/v2/payments/refunds/CAP-REFUND/up',
            'https://api-m.sandbox.paypal.com/v2/payments/captures/CAP-1/captures/CAP-2',
            'https://api-m.sandbox.paypal.com/v2/payments/captures/CAP-TRAILING/',
            'https://api-m.sandbox.paypal.com/v2/payments/captures/',
            // encoded path tricks
            'https://api-m.sandbox.paypal.com/v2/payments/captures/CAP%2F1',
            'https://api-m.sandbox.paypal.com/v2/payments/captures/%2e%2e',
            // whitespace / control characters / backslash
            ' https://api-m.sandbox.paypal.com/v2/payments/captures/CAP-SPACE',
            'https://api-m.sandbox.paypal.com/v2/payments/captures/CAP-SPACE ',
            "https://api-m.sandbox.paypal.com/v2/payments/captures/CAP-\x01CTRL",
            'https://api-m.sandbox.paypal.com/v2/payments/captures/CAP-1\\evil',
        ] as $href) {
            $this->setUp();

            $this->queueRefundResourceBodyWithLinks([
                ['rel' => 'up', 'href' => $href],
            ]);

            $resource = $this->gateway->refundResource('REFUND-ID-CAP');

            $this->assertNotNull($resource, $href);
            $this->assertNull($resource->captureId, sprintf('href "%s" is not an authoritative capture identity.', $href));
        }
    }

    /** Two DIFFERENT valid up links are ambiguous — fail closed on the conflict. */
    public function testConflictingValidUpLinksFailClosed(): void
    {
        $this->queueRefundResourceBodyWithLinks([
            ['rel' => 'up', 'href' => 'https://api-m.sandbox.paypal.com/v2/payments/captures/CAP-A'],
            ['rel' => 'up', 'href' => 'https://api-m.sandbox.paypal.com/v2/payments/captures/CAP-B'],
        ]);

        $resource = $this->gateway->refundResource('REFUND-ID-CAP');

        $this->assertNotNull($resource);
        $this->assertNull($resource->captureId, 'Two DIFFERENT valid up links are ambiguous — fail closed.');
    }

    /** Identical valid up links are not ambiguous — the same capture id converges. */
    public function testIdenticalValidUpLinksConvergeOnTheSameCaptureId(): void
    {
        $this->queueRefundResourceBodyWithLinks([
            ['rel' => 'up', 'href' => 'https://api-m.sandbox.paypal.com/v2/payments/captures/CAP-A'],
            ['rel' => 'up', 'href' => 'https://api-m.sandbox.paypal.com/v2/payments/captures/CAP-A'],
        ]);

        $resource = $this->gateway->refundResource('REFUND-ID-CAP');

        $this->assertNotNull($resource);
        $this->assertSame('CAP-A', $resource->captureId);
    }

    /** An invalid up link is ignored; a later valid one is accepted (deterministic policy). */
    public function testAnInvalidUpLinkIsIgnoredAndALaterValidUpLinkIsAccepted(): void
    {
        $this->queueRefundResourceBodyWithLinks([
            ['rel' => 'up', 'href' => '/v2/payments/captures/CAP-BAD'],
            ['rel' => 'up', 'href' => 'https://api-m.sandbox.paypal.com/v2/payments/captures/CAP-GOOD'],
        ]);

        $resource = $this->gateway->refundResource('REFUND-ID-CAP');

        $this->assertNotNull($resource);
        $this->assertSame('CAP-GOOD', $resource->captureId);
    }

    /** A non-HTTPS configured origin fails the adapter CLOSED instead of trusting response links. */
    public function testANonHttpsConfiguredApiOriginFailsTheAdapterClosed(): void
    {
        $this->gateway = $this->gatewayWithBase('http://api-m.sandbox.paypal.com');

        $this->queueToken();
        $this->transport->queueJson(200, [
            'id'        => 'REFUND-ID-CFG',
            'status'    => 'COMPLETED',
            'amount'    => ['currency_code' => 'USD', 'value' => '10.00'],
            'custom_id' => 'RF-00000000000000000000CF',
            'links'     => [
                ['rel' => 'up', 'href' => 'http://api-m.sandbox.paypal.com/v2/payments/captures/CAP-CFG'],
            ],
        ]);

        $this->expectException(GatewayUnavailable::class);
        $this->expectExceptionMessage('must use the https scheme');

        $this->gateway->refundResource('REFUND-ID-CFG');
    }

    /** A configured origin carrying a path is not a bare origin — fail closed. */
    public function testAConfiguredApiOriginWithAPathFailsTheAdapterClosed(): void
    {
        $this->gateway = $this->gatewayWithBase('https://api-m.sandbox.paypal.com/api');

        $this->queueToken();
        $this->transport->queueJson(200, [
            'id'        => 'REFUND-ID-CFG',
            'status'    => 'COMPLETED',
            'amount'    => ['currency_code' => 'USD', 'value' => '10.00'],
            'custom_id' => 'RF-00000000000000000000CF',
            'links'     => [
                ['rel' => 'up', 'href' => 'https://api-m.sandbox.paypal.com/v2/payments/captures/CAP-CFG'],
            ],
        ]);

        $this->expectException(GatewayUnavailable::class);
        $this->expectExceptionMessage('without a path');

        $this->gateway->refundResource('REFUND-ID-CFG');
    }

    /** A configured origin carrying user-info is not a bare origin — fail closed. */
    public function testAConfiguredApiOriginWithUserInfoFailsTheAdapterClosed(): void
    {
        $this->gateway = $this->gatewayWithBase('https://user:pass@api-m.sandbox.paypal.com');

        $this->queueToken();
        $this->transport->queueJson(200, [
            'id'        => 'REFUND-ID-CFG',
            'status'    => 'COMPLETED',
            'amount'    => ['currency_code' => 'USD', 'value' => '10.00'],
            'custom_id' => 'RF-00000000000000000000CF',
            'links'     => [
                ['rel' => 'up', 'href' => 'https://api-m.sandbox.paypal.com/v2/payments/captures/CAP-CFG'],
            ],
        ]);

        $this->expectException(GatewayUnavailable::class);
        $this->expectExceptionMessage('bare HTTPS origin');

        $this->gateway->refundResource('REFUND-ID-CFG');
    }

    // ----------------------------------------------------------------
    // P1-RF-02 follow-up: refund resource STATUS projection (WP-2)
    // ----------------------------------------------------------------

    /**
     * The documented refund_status vocabulary maps deliberately:
     * PENDING -> approved (the money movement is in flight — never a
     * terminal guess in either direction).
     */
    public function testRefundResourceLookupMapsThePendingStatusToApproved(): void
    {
        $this->queueToken();
        $this->transport->queueJson(200, $this->refundResourceBody('PENDING'));

        $resource = $this->gateway->refundResource('REFUND-ID-ST-1');

        $this->assertNotNull($resource);
        $this->assertSame('approved', $resource->status);
        $this->assertSame('PENDING', $resource->rawStatus);
    }

    /** CANCELLED and FAILED are definitive provider rejections -> 'rejected'. */
    public function testRefundResourceLookupMapsCancelledAndFailedToRejected(): void
    {
        foreach (['CANCELLED', 'FAILED'] as $rawStatus) {
            $this->setUp();

            $this->queueToken();
            $this->transport->queueJson(200, $this->refundResourceBody($rawStatus));

            $resource = $this->gateway->refundResource('REFUND-ID-ST-' . $rawStatus);

            $this->assertNotNull($resource, $rawStatus);
            $this->assertSame('rejected', $resource->status, $rawStatus);
            $this->assertSame($rawStatus, $resource->rawStatus);
        }
    }

    /**
     * An UNKNOWN provider status is UNRESOLVED — fail closed, never
     * guessed into a terminal state that would release the reservation
     * (WP-2: unknown values require investigation; the reservation is
     * held).
     */
    public function testRefundResourceLookupMapsAnUnknownStatusToUnresolvedFailClosed(): void
    {
        $this->queueToken();
        $this->transport->queueJson(200, $this->refundResourceBody('MYSTERY_STATE'));

        $resource = $this->gateway->refundResource('REFUND-ID-ST-U');

        $this->assertNotNull($resource);
        $this->assertSame('unresolved', $resource->status);
        $this->assertSame('MYSTERY_STATE', $resource->rawStatus);
    }

    /** A well-formed-looking resource WITHOUT a status fails closed (malformed contract, never a guess). */
    public function testRefundResourceLookupWithoutAStatusFailsClosed(): void
    {
        $this->queueToken();

        $body = $this->refundResourceBody('COMPLETED');
        unset($body['status']);

        $this->transport->queueJson(200, $body);

        $this->expectException(GatewayUnavailable::class);
        $this->expectExceptionMessage('missing status');

        $this->gateway->refundResource('REFUND-ID-NOSTATUS');
    }

    /** A resource WITHOUT a currency fails closed. */
    public function testRefundResourceLookupWithoutACurrencyFailsClosed(): void
    {
        $this->queueToken();

        $body = $this->refundResourceBody('COMPLETED');
        $body['amount'] = ['value' => '10.00'];

        $this->transport->queueJson(200, $body);

        $this->expectException(GatewayUnavailable::class);
        $this->expectExceptionMessage('missing currency');

        $this->gateway->refundResource('REFUND-ID-NOCUR');
    }

    // ----------------------------------------------------------------
    // P1-FIN-RR-04 — strict provider resource identity (the response is
    // the ONLY identity source; the request path id is never echoed)
    // ----------------------------------------------------------------

    /**
     * A response answering a DIFFERENT movement id than requested carries
     * that ACTUAL id — the DTO never masquerades as the requested one,
     * so the callers' exact-match verification refuses it (Test B).
     */
    public function testRefundResourceCarriesTheActualResponseIdNeverTheRequestEcho(): void
    {
        $this->queueToken();
        $this->transport->queueJson(200, [
            'id'        => 'REFUND-ID-ACTUAL-9',
            'status'    => 'COMPLETED',
            'amount'    => ['currency_code' => 'USD', 'value' => '10.00'],
            'custom_id' => 'RF-00000000000000000000RR4',
            'links'     => [
                ['rel' => 'up', 'href' => 'https://api-m.sandbox.paypal.com/v2/payments/captures/CAPTURE-RR4-1'],
            ],
        ]);

        $resource = $this->gateway->refundResource('REFUND-ID-REQUESTED-9');

        $this->assertNotNull($resource);
        $this->assertSame('REFUND-ID-ACTUAL-9', $resource->refundId, 'The ACTUAL response id — never the request echo.');
        $this->assertNotSame('REFUND-ID-REQUESTED-9', $resource->refundId);
        $this->assertSame('RF-00000000000000000000RR4', $resource->customId);
        $this->assertSame('CAPTURE-RR4-1', $resource->captureId);
        $this->assertSame(1000, $resource->amountMinor, 'Amount value parsed from the response.');
        $this->assertSame('USD', $resource->currency, 'Currency parsed from the response.');
        $this->assertSame('processed', $resource->status);
        $this->assertSame('COMPLETED', $resource->rawStatus);
    }

    /** A response WITHOUT an id is a malformed resource contract — the identity is never fabricated from the request (Test C). */
    public function testRefundResourceLookupWithoutAnIdFailsClosed(): void
    {
        $this->queueToken();

        $body = $this->refundResourceBody('COMPLETED');
        unset($body['id']);

        $this->transport->queueJson(200, $body);

        $this->expectException(GatewayUnavailable::class);
        $this->expectExceptionMessage('missing id');

        $this->gateway->refundResource('REFUND-ID-REQUESTED-C');
    }

    /** A response without custom_id leaves the correlation NULL — never substituted with the request's expectation (Test D shape). */
    public function testRefundResourceLookupWithoutACustomIdLeavesTheCorrelationNull(): void
    {
        $this->queueToken();

        $body = $this->refundResourceBody('COMPLETED');
        unset($body['custom_id']);

        $this->transport->queueJson(200, $body);

        $resource = $this->gateway->refundResource('REFUND-ID-BODY');

        $this->assertNotNull($resource);
        $this->assertNull($resource->customId, 'The correlation stays null — the caller refuses it (no fallback).');
        $this->assertSame('REFUND-ID-BODY', $resource->refundId, 'The movement id still carries the response\'s actual value.');
    }

    /** The refund POST maps an UNKNOWN provider status to 'unresolved' (never a rejection guess). */
    public function testRefundPostMapsAnUnknownRefundStatusToUnresolved(): void
    {
        $this->queueToken();
        $this->transport->queueJson(201, [
            'id'     => 'REFUND-POST-U',
            'status' => 'SOME_NEW_STATE',
        ]);

        $result = $this->gateway->refund(new RefundGatewayRequest(
            providerTxnId: 'CAPTURE-POST-1',
            amountMinor: 1000,
            currency: 'USD',
            reason: 'adapter test',
            refundRef: 'RF-' . str_pad(substr(md5('refund-post-u'), 0, 22), 22, '0'),
            providerRequestId: 'refund-RF-' . str_pad(substr(md5('refund-post-u'), 0, 22), 22, '0'),
        ));

        $this->assertSame('unresolved', $result->status, 'Unknown provider vocabulary never becomes a rejection guess.');
        $this->assertSame('SOME_NEW_STATE', $result->rawStatus);
    }

    /** The refund POST maps CANCELLED (a definitive provider rejection) to 'rejected'. */
    public function testRefundPostMapsCancelledToRejected(): void
    {
        $this->queueToken();
        $this->transport->queueJson(201, [
            'id'     => 'REFUND-POST-C',
            'status' => 'CANCELLED',
        ]);

        $ref = 'RF-' . str_pad(substr(md5('refund-post-c'), 0, 22), 22, '0');

        $result = $this->gateway->refund(new RefundGatewayRequest(
            providerTxnId: 'CAPTURE-POST-2',
            amountMinor: 1000,
            currency: 'USD',
            reason: 'adapter test',
            refundRef: $ref,
            providerRequestId: 'refund-' . $ref,
        ));

        $this->assertSame('rejected', $result->status);
        $this->assertSame('CANCELLED', $result->rawStatus);
    }

    /**
     * @return array<string, mixed> a well-formed refund resource body with a scripted status
     */
    private function refundResourceBody(string $status): array
    {
        return [
            'id'        => 'REFUND-ID-BODY',
            'status'    => $status,
            'amount'    => ['currency_code' => 'USD', 'value' => '10.00'],
            'custom_id' => 'RF-00000000000000000000ST',
            'links'     => [
                ['rel' => 'up', 'href' => 'https://api-m.sandbox.paypal.com/v2/payments/captures/CAPTURE-ST-1'],
            ],
        ];
    }
}
