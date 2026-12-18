<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Payment failed event (PAY-003; PRD §8.4). Emitted by ProcessWebhook
 * after a signature-verified payment_failed event whose amount/currency
 * matched the order snapshot; appended inside the same transaction as
 * the failed transaction + failed attempt + markPaymentFailed order
 * mutation (invariant 15).
 *
 * Payload contract (schema v1):
 *   ['order_id' => int, 'attempt_ref' => string, 'provider' => string,
 *    'amount_minor' => int, 'currency' => string]
 *
 * @covers PAY-003 PAY-004
 */
final class PaymentFailed extends DomainEvent
{
    public function __construct(
        private readonly int $orderId,
        private readonly string $attemptRef,
        private readonly string $provider,
        private readonly int $amountMinor,
        private readonly string $currency,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'payment.failed';
    }

    public function aggregateId(): int
    {
        return $this->orderId;
    }

    /**
     * @return array{order_id: int, attempt_ref: string, provider: string, amount_minor: int, currency: string}
     */
    public function payload(): array
    {
        return [
            'order_id'     => $this->orderId,
            'attempt_ref'  => $this->attemptRef,
            'provider'     => $this->provider,
            'amount_minor' => $this->amountMinor,
            'currency'     => $this->currency,
        ];
    }
}
