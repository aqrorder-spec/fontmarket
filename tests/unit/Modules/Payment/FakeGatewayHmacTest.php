<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Modules\Payment\Domain\Contracts\Gateway\IncomingWebhook;
use Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayRequest;
use Modules\Payment\Domain\Exceptions\WebhookSignatureInvalid;
use Modules\Payment\Infrastructure\Adapters\FakePaymentGateway;
use Tests\Support\TestCase;

/**
 * Fake gateway HMAC scheme (PAY-003): the X-Fake-Signature header is
 * hash_hmac('sha256', rawBody, secret) — hash equivalence, tamper
 * rejection, and the redacted verified payload (PAY-005).
 *
 * @covers PAY-003 PAY-005
 */
final class FakeGatewayHmacTest extends TestCase
{
    private FakePaymentGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gateway = new FakePaymentGateway();
    }

    /**
     * The exact documented signature scheme: sha256-HMAC over the raw
     * body with the env-configured secret, compared with hash_equals.
     */
    public function testSignatureMatchesDocumentedHmacScheme(): void
    {
        $rawBody = '{"event_id":"evt-1","transaction_id":"ftxn-1","event_kind":"payment_succeeded","order_reference":"FM-X","amount_minor":4500,"currency":"USD"}';

        $expected = hash_hmac('sha256', $rawBody, (string) env('payment.fakeWebhookSecret', 'dev-secret'));

        $this->assertSame($expected, $this->gateway->sign($rawBody));

        $event = $this->gateway->verifyWebhook(new IncomingWebhook(
            'fake',
            ['X-Fake-Signature' => $expected],
            $rawBody,
        ));

        $this->assertSame('evt-1', $event->providerEventId);
    }

    public function testTamperedBodyFailsVerification(): void
    {
        $rawBody = '{"event_id":"evt-1","transaction_id":"ftxn-1","event_kind":"payment_succeeded","order_reference":"FM-X","amount_minor":4500,"currency":"USD"}';

        $signature = $this->gateway->sign($rawBody);

        $this->expectException(WebhookSignatureInvalid::class);

        $this->gateway->verifyWebhook(new IncomingWebhook(
            'fake',
            ['X-Fake-Signature' => $signature],
            $rawBody . ' ',
        ));
    }

    public function testMissingHeaderFailsVerification(): void
    {
        $this->expectException(WebhookSignatureInvalid::class);

        $this->gateway->verifyWebhook(new IncomingWebhook('fake', [], '{}'));
    }

    public function testMalformedBodyFailsVerificationWithoutEchoingIt(): void
    {
        $rawBody = 'not-json-at-all';

        $this->expectException(WebhookSignatureInvalid::class);

        $this->gateway->verifyWebhook(new IncomingWebhook(
            'fake',
            ['X-Fake-Signature' => $this->gateway->sign($rawBody)],
            $rawBody,
        ));
    }

    public function testMissingRequiredKeyFailsVerification(): void
    {
        $rawBody = (string) json_encode(['event_id' => 'evt-1', 'amount_minor' => 100]);

        $this->expectException(WebhookSignatureInvalid::class);

        $this->gateway->verifyWebhook(new IncomingWebhook(
            'fake',
            ['X-Fake-Signature' => $this->gateway->sign($rawBody)],
            $rawBody,
        ));
    }

    /**
     * PAY-005: the verified event carries a whitelist-rebuilt payload —
     * extra keys the provider may have sent (secrets, card data) never
     * survive into the stored record.
     */
    public function testVerifiedEventPayloadIsRedactedToTheWhitelist(): void
    {
        $rawBody = (string) json_encode([
            'event_id'       => 'evt-1',
            'transaction_id' => 'ftxn-1',
            'event_kind'    => 'payment_succeeded',
            'order_reference' => 'FM-X',
            'amount_minor'  => 4500,
            'currency'      => 'USD',
            'card_pan'       => '4111111111111111',
            'secret_token'   => 'super-secret',
        ]);

        $event = $this->gateway->verifyWebhook(new IncomingWebhook(
            'fake',
            ['X-Fake-Signature' => $this->gateway->sign($rawBody)],
            $rawBody,
        ));

        $this->assertStringNotContainsString('4111111111111111', $event->rawRedactedPayload);
        $this->assertStringNotContainsString('super-secret', $event->rawRedactedPayload);

        $decoded = json_decode($event->rawRedactedPayload, true);

        $this->assertSame(
            ['event_id', 'transaction_id', 'event_kind', 'order_reference', 'amount_minor', 'currency'],
            array_keys($decoded),
        );
    }

    /**
     * Case-insensitive header lookup (the transport normalizes header
     * names; adapters must not depend on one canonical casing).
     */
    public function testSignatureHeaderLookupIsCaseInsensitive(): void
    {
        $rawBody = '{"event_id":"evt-1","transaction_id":"ftxn-1","event_kind":"payment_failed","order_reference":"FM-X","amount_minor":4500,"currency":"USD"}';

        $signature = $this->gateway->sign($rawBody);

        $event = $this->gateway->verifyWebhook(new IncomingWebhook(
            'fake',
            ['x-fake-signature' => $signature],
            $rawBody,
        ));

        $this->assertSame('payment_failed', $event->eventKind);
    }

    /**
     * buildSandboxWebhook produces a body/signature pair that the same
     * gateway verifies (the sandbox trigger contract).
     */
    public function testSandboxWebhookPairRoundTripsThroughVerification(): void
    {
        $pair = $this->gateway->buildSandboxWebhook('FM-Sandbox', 2500, 'USD', 'payment_succeeded');

        $event = $this->gateway->verifyWebhook(new IncomingWebhook('fake', $pair['headers'], $pair['rawBody']));

        $this->assertSame('FM-Sandbox', $event->orderReference);
        $this->assertSame(2500, $event->amountMinor);
    }

    /**
     * createPayment/statusFor round trip (PAY-006 inquiry basis).
     */
    public function testStatusForAnswersForKnownReferencesOnly(): void
    {
        $result = $this->gateway->createPayment(new PaymentGatewayRequest(
            orderId: 5,
            orderNumber: 'FM-X',
            amountMinor: 4500,
            currency: 'USD',
            returnUrl: '/account/orders',
            cancelUrl: null,
            idempotencyKey: 'hmac-test-key',
        ));

        $this->assertNull($this->gateway->statusFor('unknown-reference'));

        $status = $this->gateway->statusFor($result->reference);

        $this->assertNotNull($status);
        $this->assertSame('succeeded', $status->status);
        $this->assertSame(4500, $status->amountMinor);
        $this->assertSame('USD', $status->currency);
    }

    // ------------------------------------------------------------------
    // ADR-0027 (audit PAY-004): the dev-secret default exists ONLY
    // outside production — under production an unset webhook secret is a
    // hard failure, never a silently-known public HMAC key.
    // ------------------------------------------------------------------

    public function testUnsetSecretRefusesToFallBackToDevSecretUnderProduction(): void
    {
        self::setEnvironment('production');
        self::clearSecretEnv();

        try {
            $this->gateway->sign('{"event_id":"evt-1"}');
            self::fail('An unset payment.fakeWebhookSecret must fail closed under production (ADR-0027).');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('payment.fakeWebhookSecret', $exception->getMessage());
            self::assertStringContainsString('production', $exception->getMessage());
        } finally {
            self::setEnvironment('testing');
        }
    }

    public function testExplicitSecretStillSignsUnderProduction(): void
    {
        self::setEnvironment('production');
        self::setSecret('owner-set-secret-value');

        try {
            $rawBody = '{"event_id":"evt-2","transaction_id":"ftxn-2","event_kind":"payment_succeeded","order_reference":"FM-Y","amount_minor":100,"currency":"USD"}';

            $expected = hash_hmac('sha256', $rawBody, 'owner-set-secret-value');

            $this->assertSame($expected, $this->gateway->sign($rawBody));
        } finally {
            self::clearSecretEnv();
            self::setEnvironment('testing');
        }
    }

    private static function setEnvironment(string $environment): void
    {
        putenv('CI_ENVIRONMENT=' . $environment);
        $_ENV['CI_ENVIRONMENT'] = $environment;
        $_SERVER['CI_ENVIRONMENT'] = $environment;
    }

    private static function setSecret(string $secret): void
    {
        putenv('payment.fakeWebhookSecret=' . $secret);
        $_ENV['payment.fakeWebhookSecret'] = $secret;
        $_SERVER['payment.fakeWebhookSecret'] = $secret;
    }

    private static function clearSecretEnv(): void
    {
        putenv('payment.fakeWebhookSecret');
        unset($_ENV['payment.fakeWebhookSecret'], $_SERVER['payment.fakeWebhookSecret']);
    }
}
