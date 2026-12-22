<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Payment;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Order\OrderTestDatabase;
use Tests\Support\Payment\PaymentTestDatabase;
use Tests\Support\TestCase;

/**
 * Webhook route over the full HTTP surface (PAY-003/PAY-004; feature
 * lane): POST /webhooks/payments/fake with the real fake gateway — a
 * bad signature answers 401 (and lands the forensics row with
 * signature_valid=0); a valid signature applies the business effect
 * once (order paid, verified transaction); a re-delivered event answers
 * 200 {duplicate: true} and never re-marks.
 *
 * The signature is computed in-test with the documented scheme
 * (hash_hmac('sha256', rawBody, env payment.fakeWebhookSecret)) — the
 * test acts as the provider side, exactly like the sandbox trigger.
 *
 * @covers PAY-003 PAY-004 PAY-005
 */
final class WebhookRouteTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    /**
     * Staging is explicit (PaymentTestDatabase mirrors the production
     * migration order incl. the Order FK parents), so the trait's own
     * migration runner stays off.
     */
    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private const BUYER = 7;

    private const ORDER_NUMBER = 'FM-PayFeatureTest000001';

    private const TOTAL_MINOR = 4500;

    private int $orderId;

    protected function setUp(): void
    {
        parent::setUp();

        PaymentTestDatabase::stageAll([self::BUYER]);

        $this->orderId = OrderTestDatabase::order(self::BUYER, self::ORDER_NUMBER, [
            'subtotal_minor' => self::TOTAL_MINOR,
            'total_minor'    => self::TOTAL_MINOR,
        ]);

        // The attempt this webhook confirms (InitiatePayment output shape).
        PaymentTestDatabase::attempt($this->orderId, 'pay-feature-key-1');
    }

    protected function tearDown(): void
    {
        PaymentTestDatabase::regressAll();

        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array{rawBody: string, signature: string}
     */
    private function webhook(array $overrides = []): array
    {
        $rawBody = (string) json_encode([
            'event_id'       => $overrides['event_id'] ?? 'evt-feature-1',
            'transaction_id' => $overrides['transaction_id'] ?? 'ftxn-feature-1',
            'event_kind'    => $overrides['event_kind'] ?? 'payment_succeeded',
            'order_reference' => $overrides['order_reference'] ?? self::ORDER_NUMBER,
            'amount_minor'  => $overrides['amount_minor'] ?? self::TOTAL_MINOR,
            'currency'      => $overrides['currency'] ?? 'USD',
        ], JSON_THROW_ON_ERROR);

        return [
            'rawBody'   => $rawBody,
            'signature' => hash_hmac('sha256', $rawBody, (string) env('payment.fakeWebhookSecret', 'dev-secret')),
        ];
    }

    /**
     * @param array{rawBody: string, signature: string} $webhook
     */
    private function postWebhook(array $webhook): \CodeIgniter\Test\TestResponse
    {
        return $this
            ->withHeaders(['X-Fake-Signature' => $webhook['signature']])
            ->withBody($webhook['rawBody'])
            ->post('webhooks/payments/fake');
    }

    // ----------------------------------------------------------------
    // PAY-003: signature verification on the HTTP surface
    // ----------------------------------------------------------------

    public function testBadSignatureIsRejectedWith401(): void
    {
        $webhook = $this->webhook();

        $result = $this
            ->withHeaders(['X-Fake-Signature' => 'not-a-hmac'])
            ->withBody($webhook['rawBody'])
            ->post('webhooks/payments/fake');

        $result->assertStatus(401);
        $result->assertJSONFragment(['error' => ['code' => 'PAYMENT_WEBHOOK_SIGNATURE_INVALID']]);

        // The rejected event is recorded for forensics (signature_valid=0,
        // redacted payload only) and nothing was processed.
        $this->assertSame(
            1,
            db()->table('payment_webhook_events')->where('signature_valid', 0)->countAllResults(),
        );
        $this->assertSame(
            0,
            db()->table('payment_transactions')->countAllResults(),
            'A rejected signature never touches payment state.',
        );
        $this->assertSame(
            'pending_payment',
            db()->table('orders')->select('status')->where('id', $this->orderId)->get()->getRowArray()['status'],
        );
    }

    public function testUnknownProviderIsRejectedWith404(): void
    {
        $webhook = $this->webhook();

        $result = $this
            ->withHeaders(['X-Fake-Signature' => $webhook['signature']])
            ->withBody($webhook['rawBody'])
            ->post('webhooks/payments/doesnotexist');

        $result->assertStatus(404);
        $result->assertJSONFragment(['error' => ['code' => 'PAYMENT_PROVIDER_UNKNOWN']]);
    }

    /**
     * Session-15 header passthrough: the controller forwards the FULL
     * header map to the application service (the old code hard-coded
     * X-Fake-Signature only, which would starve the PayPal adapter of
     * its PayPal-Transmission-* / PayPal-Cert-Url / PayPal-Auth-Algo
     * signature material). Extra provider-style headers ride along
     * untouched; the fake adapter picks what it needs.
     */
    public function testFullHeaderMapPassesThroughIncludingProviderStyleHeaders(): void
    {
        $webhook = $this->webhook(['event_id' => 'evt-feature-hdr-1', 'transaction_id' => 'ftxn-feature-hdr-1']);

        $result = $this
            ->withHeaders([
                'X-Fake-Signature'     => $webhook['signature'],
                'PayPal-Auth-Algo'     => 'SHA256withRSA',
                'PayPal-Cert-Url'      => 'https://cert.example.com/cert',
                'PayPal-Transmission-Id' => 'transmission-1',
                'PayPal-Transmission-Sig' => 'sig-placeholder',
                'PayPal-Transmission-Time' => '2026-12-22T00:00:00Z',
                'X-Custom-Probe'       => 'rides-along',
            ])
            ->withBody($webhook['rawBody'])
            ->post('webhooks/payments/fake');

        $result->assertStatus(200);
        $result->assertJSONFragment(['processed' => true, 'duplicate' => false]);
    }

    /**
     * Adapters do case-insensitive header lookups (IncomingWebhook::
     * header), so a differently-cased signature header still verifies —
     * proof the passthrough map keeps the inbound casing intact while
     * lookups stay caseless.
     */
    public function testSignatureHeaderLookupIsCaseInsensitive(): void
    {
        $webhook = $this->webhook(['event_id' => 'evt-feature-case-1', 'transaction_id' => 'ftxn-feature-case-1']);

        $result = $this
            ->withHeaders(['x-fake-signature' => $webhook['signature']])
            ->withBody($webhook['rawBody'])
            ->post('webhooks/payments/fake');

        $result->assertStatus(200);
        $result->assertJSONFragment(['processed' => true, 'duplicate' => false]);
    }

    // ----------------------------------------------------------------
    // PAY-004: single business effect, idempotent re-delivery
    // ----------------------------------------------------------------

    public function testValidWebhookMarksTheOrderPaidOnce(): void
    {
        $webhook = $this->webhook();

        $result = $this->postWebhook($webhook);

        $result->assertStatus(200);
        $result->assertJSONFragment(['processed' => true, 'duplicate' => false]);
        $result->assertJSONFragment(['event_kind' => 'payment_succeeded']);

        $order = db()->table('orders')->select('status, paid_at')->where('id', $this->orderId)->get()->getRowArray();

        $this->assertSame('paid', $order['status']);
        $this->assertNotNull($order['paid_at']);

        $this->assertSame(1, db()->table('payment_transactions')->where('status', 'verified')->countAllResults());
        $this->assertSame(
            'succeeded',
            db()->table('payment_attempts')->select('status')->where('order_id', $this->orderId)->get()->getRowArray()['status'],
        );
    }

    public function testReDeliveredWebhookAnswersDuplicateTrueAndNeverReMarks(): void
    {
        $webhook = $this->webhook(['event_id' => 'evt-feature-dup', 'transaction_id' => 'ftxn-feature-dup']);

        $first = $this->postWebhook($webhook);

        // CI4 feature requests share ONE Response object per test (the app
        // instance is reused across call()s), so a later request MUTATES the
        // earlier TestResponse's body — assert the first response BEFORE
        // firing the second, or both bodies read as the second's.
        $first->assertStatus(200);
        $first->assertJSONFragment(['processed' => true, 'duplicate' => false]);

        $second = $this->postWebhook($webhook);

        $second->assertStatus(200);
        $second->assertJSONFragment(['duplicate' => true, 'processed' => false]);

        // Single business effect (PAY-004): one verified transaction, one
        // markPaid history row, one webhook record.
        $this->assertSame(1, db()->table('payment_transactions')->countAllResults());
        $this->assertSame(
            1,
            db()->table('order_status_histories')->where('to_status', 'paid')->countAllResults(),
        );
        $this->assertSame(1, db()->table('payment_webhook_events')->countAllResults());
    }
}
