<?php

declare(strict_types=1);

namespace Tests\Support\Checkout;

use Modules\Payment\Application\Contracts\InitiatePaymentInterface;
use Modules\Payment\Application\DTO\InitiatePaymentRequest;
use Modules\Payment\Application\DTO\PaymentInstruction;

/**
 * Test double for the FROZEN Payment module initiation seam consumed by
 * Checkout (InitiatePaymentInterface — PRD §8.3 command contract):
 * records every initiation request for field-level assertions and
 * returns a scripted payment instruction (redirect URL + attempt
 * reference).
 */
final class FakeInitiatePayment implements InitiatePaymentInterface
{
    /** @var list<InitiatePaymentRequest> initiation requests in call order */
    public array $requests = [];

    public function __construct(
        private readonly ?string $redirectUrl = 'https://pay.example.test/session/attempt',
        private readonly string $attemptReference = 'PAY-FAKE-ATTEMPT-0001',
        private readonly string $status = 'pending',
    ) {
    }

    public function initiate(InitiatePaymentRequest $request): PaymentInstruction
    {
        $this->requests[] = $request;

        return new PaymentInstruction(
            'fake',
            $this->attemptReference,
            $this->redirectUrl,
            $this->status,
            '2026-12-19 12:00:00',
        );
    }
}
