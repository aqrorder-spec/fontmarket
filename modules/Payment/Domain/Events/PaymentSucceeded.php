<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Payment succeeded event (PAY-003/PAY-004; PRD §8.4). Emitted by
 * ProcessWebhook after a signature-verified payment_succeeded event
 * whose amount/currency matched the order snapshot — the ONLY path that
 * sets the paid state (browser redirects are never proof, PRD §6.6).
 * Appended to the outbox inside the same transaction as the verified
 * transaction + succeeded attempt + markPaid order mutation
 * (invariant 15).
 *
 * Payload contract (schema v1):
 *   ['order_id' => int, 'attempt_ref' => string, 'provider' => string,
 *    'amount_minor' => int, 'currency' => string]
 *
 * Cross-module consumers: the payment.paid correlation is the Order
 * module's own order.paid (markPaid); Finance (wave 5) reads this event
 * for the payment-side ledger construction context.
 *
 * @covers PAY-003 PAY-004
 */
final class PaymentSucceeded extends DomainEvent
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
        return 'payment.succeeded';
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
