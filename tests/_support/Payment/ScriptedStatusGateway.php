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

    /** @var list<string> every provider reference statusFor() was asked for, in order */
    public array $inquiredReferences = [];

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
}
