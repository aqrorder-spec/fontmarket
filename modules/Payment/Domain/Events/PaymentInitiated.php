<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Payment initiated event (PAY-001/PAY-002; PRD §8.4). Emitted by
 * InitiatePayment when an attempt is created against a verified order
 * snapshot; appended to the outbox inside the same transaction as the
 * attempt insert (invariant 15).
 *
 * Payload contract (schema v1):
 *   ['order_id' => int, 'attempt_ref' => string, 'provider' => string,
 *    'amount_minor' => int, 'currency' => string]
 *
 * No secrets — provider identity and money only (PRD §14.1 L6).
 *
 * @covers PAY-001 PAY-002
 */
final class PaymentInitiated extends DomainEvent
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
        return 'payment.initiated';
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
