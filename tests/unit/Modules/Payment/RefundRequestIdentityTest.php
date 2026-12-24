<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayRequest;
use Tests\Support\Payment\FixedClock;
use Tests\Support\TestCase;

/**
 * P1-RF-02 (financial P1 follow-up, Batch B): the provider idempotency key
 * for a refund operation is a PURE FUNCTION of the persisted refundRef —
 * stable across retries of the SAME operation, distinct for every DISTINCT
 * operation, even when capture and amount are identical.
 *
 * @covers P1-RF-02
 */
final class RefundRequestIdentityTest extends TestCase
{
    public function testTheProviderRequestKeyIsADeterministicFunctionOfTheRefundRef(): void
    {
        $a = 'RF-0000000000000000000001';
        $b = 'RF-0000000000000000000002';

        $first  = RefundGatewayRequest::deriveProviderRequestId($a);
        $second = RefundGatewayRequest::deriveProviderRequestId($a);

        $this->assertSame($first, $second, 'The same refundRef derives the SAME provider request key on every derivation.');
        $this->assertNotSame($first, RefundGatewayRequest::deriveProviderRequestId($b), 'A distinct refundRef derives a DISTINCT key.');
    }

    public function testTwoDistinctOperationsForTheSameCaptureAndAmountCarryDistinctKeys(): void
    {
        $requestA = new RefundGatewayRequest(
            providerTxnId: 'CAPTURE-9',
            amountMinor: 1000,
            currency: 'USD',
            reason: 'first partial refund',
            refundRef: 'RF-000000000000000000000A',
            providerRequestId: RefundGatewayRequest::deriveProviderRequestId('RF-000000000000000000000A'),
        );

        $requestB = new RefundGatewayRequest(
            providerTxnId: 'CAPTURE-9',
            amountMinor: 1000,
            currency: 'USD',
            reason: 'second partial refund',
            refundRef: 'RF-000000000000000000000B',
            providerRequestId: RefundGatewayRequest::deriveProviderRequestId('RF-000000000000000000000B'),
        );

        $this->assertSame('CAPTURE-9', $requestA->providerTxnId);
        $this->assertSame(1000, $requestA->amountMinor);

        $this->assertNotSame(
            $requestA->providerRequestId,
            $requestB->providerRequestId,
            'Two DISTINCT refund operations for the same capture and the same amount must NEVER share one provider idempotency key.',
        );

        $this->assertSame($requestA->refundRef, $requestA->toArray()['refund_ref']);
        $this->assertSame($requestA->providerRequestId, $requestA->toArray()['provider_request_id']);
    }

    public function testTheDerivedKeyIsPrefixedStableAndProviderSafe(): void
    {
        $key = RefundGatewayRequest::deriveProviderRequestId('RF-000000000000000000000X');

        $this->assertSame('refund-RF-000000000000000000000X', $key, 'The derivation is the documented literal: "refund-" + refundRef.');
        $this->assertMatchesRegularExpression('/^refund-RF-[0-9A-Za-z]{22}$/', $key);
        $this->assertLessThanOrEqual(64, strlen($key), 'The key stays within the provider header safety budget.');
    }

    public function testTheDerivationRefusesAnEmptyRefundRef(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        RefundGatewayRequest::deriveProviderRequestId('');
    }
}
