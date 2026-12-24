<?php

declare(strict_types=1);

namespace Tests\Support\Payment;

use Modules\Payment\Domain\Contracts\Gateway\IncomingWebhook;
use Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayRequest;
use Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayResult;
use Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayStatus;
use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayRequest;
use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResult;
use Modules\Payment\Domain\Contracts\Gateway\VerifiedPaymentEvent;
use Modules\Payment\Domain\Contracts\PaymentGatewayInterface;

/**
 * Scripted status-inquiry gateway (ReconcilePayments test lane):
 * answers statusFor() from a reference -> PaymentGatewayStatus script
 * and RECORDS every inquiry reference so tests can assert exactly
 * WHICH provider references were asked (the stored-column vs
 * redirect-parse distinction is the whole point of the lane).
 *
 * createPayment/verifyWebhook/refund are not used by reconciliation
 * and throw (a lane that reaches them is testing the wrong command).
 */
final class ScriptedStatusGateway implements PaymentGatewayInterface
{
    /** @var array<string, PaymentGatewayStatus> provider reference => scripted answer */
    public array $statusScript = [];

    /** @var array<string, PaymentGatewayStatus> provider reference => scripted capture answer */
    public array $captureScript = [];

    /** @var list<string> every provider reference statusFor() was asked for, in order */
    public array $inquiredReferences = [];

    /** @var list<array{reference: string, idempotencyKey: string}> every capture() call, in order */
    public array $captureCalls = [];

    /** @var \Throwable|null when set, capture() throws this instead of answering */
    public ?\Throwable $captureFailure = null;

    /** @var array<string, ?\Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResource> movement id => scripted refund-resource answer (P2-RR-09 lanes; null = the 404 posture) */
    public array $refundResourceScript = [];

    /** @var list<string> every movement id refundResource() was asked for, in order */
    public array $refundResourceLookups = [];

    public function __construct(private readonly string $providerId = 'paypal')
    {
    }

    public function provider(): string
    {
        return $this->providerId;
    }

    public function statusFor(string $providerReference): ?PaymentGatewayStatus
    {
        $this->inquiredReferences[] = $providerReference;

        return $this->statusScript[$providerReference] ?? null;
    }

    /**
     * PAY-005 (wave 4) lane hook: scripted capture answers + call journal
     * (reference + the idempotency key the command handed over — the
     * stable-key discipline is what the lanes assert).
     */
    public function capture(string $providerReference, string $idempotencyKey): PaymentGatewayStatus
    {
        $this->captureCalls[] = ['reference' => $providerReference, 'idempotencyKey' => $idempotencyKey];

        if ($this->captureFailure !== null) {
            throw $this->captureFailure;
        }

        return $this->captureScript[$providerReference]
            ?? throw new \LogicException(
                'ScriptedStatusGateway: no scripted capture answer for reference ' . $providerReference . '.',
            );
    }

    public function createPayment(PaymentGatewayRequest $request): PaymentGatewayResult
    {
        throw new \LogicException('ScriptedStatusGateway serves status inquiries only.');
    }

    public function verifyWebhook(IncomingWebhook $webhook): VerifiedPaymentEvent
    {
        throw new \LogicException('ScriptedStatusGateway serves status inquiries only.');
    }

    public function refund(RefundGatewayRequest $request): RefundGatewayResult
    {
        throw new \LogicException('ScriptedStatusGateway serves status inquiries only.');
    }

    /** P1-RF-02: the refund-resource lookup is refund-lane-only territory — P2-RR-09: scripted answers for the recovery-identity lanes (no scripted answer = a lane bug, never a guess). */
    public function refundResource(string $providerRefundId): ?\Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResource
    {
        $this->refundResourceLookups[] = $providerRefundId;

        if (array_key_exists($providerRefundId, $this->refundResourceScript)) {
            return $this->refundResourceScript[$providerRefundId];
        }

        throw new \LogicException(
            'ScriptedStatusGateway: no scripted refund-resource answer for movement ' . $providerRefundId . '.',
        );
    }
}
