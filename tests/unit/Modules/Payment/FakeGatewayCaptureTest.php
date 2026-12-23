<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayRequest;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use Modules\Payment\Infrastructure\Adapters\FakePaymentGateway;
use Tests\Support\TestCase;

/**
 * The fake gateway's capture (PAY-005 wave 4) — the deterministic
 * capture-capable stand-in for local flows and the feature lanes: a
 * known session reference captures at the session's own server-known
 * amount (the peer of statusFor), an unknown reference fails closed.
 *
 * @covers PAY-005
 */
final class FakeGatewayCaptureTest extends TestCase
{
    private function request(int $amountMinor = 4500): PaymentGatewayRequest
    {
        return new PaymentGatewayRequest(
            orderId: 5,
            orderNumber: 'FM-FakeCapTest000000001',
            amountMinor: $amountMinor,
            currency: 'USD',
            returnUrl: 'https://marketplace.test/account/orders',
            cancelUrl: 'https://marketplace.test/cart',
            idempotencyKey: 'fake-cap-key-1',
        );
    }

    public function testACreatedSessionCapturesAtItsOwnServerKnownAmount(): void
    {
        $gateway = new FakePaymentGateway();

        $created = $gateway->createPayment($this->request(4500));

        $status = $gateway->capture($created->reference, 'cap-fake-cap-key-1');

        $this->assertSame('succeeded', $status->status);
        $this->assertSame('ftxn-' . $created->reference, $status->providerTxnId);
        $this->assertSame(4500, $status->amountMinor);
        $this->assertSame('USD', $status->currency);
    }

    public function testAnUnknownCaptureReferenceFailsClosed(): void
    {
        $gateway = new FakePaymentGateway();

        $this->expectException(GatewayUnavailable::class);

        $gateway->capture('fakesn-not-a-session', 'cap-key');
    }
}
