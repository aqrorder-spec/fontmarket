<?php

declare(strict_types=1);

namespace Modules\Order\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Order paid event (PAY-001/PAY-007; PRD §8.4). Emitted by
 * MutateOrderStatus::markPaid when the provider confirms payment; appended
 * to the outbox inside the same transaction as the status write
 * (invariant 15).
 *
 * Payload contract (schema v1):
 *   ['order_id' => int, 'buyer_id' => int, 'status' => 'paid',
 *    'currency' => string, 'total_minor' => int,
 *    'provider_reference' => string]
 *
 * provider_reference is the provider-side transaction reference only —
 * never provider secrets/tokens (PRD §14.1 L6).
 *
 * Cross-module consumers: License part 3 (entitlement issuance LIC-003),
 * Finance (ledger construction FIN-001), Notification (receipt).
 *
 * @covers PAY-001 PAY-007 LIC-003
 */
final class OrderPaid extends DomainEvent
{
    public function __construct(
        private readonly int $orderId,
        private readonly int $buyerId,
        private readonly string $currency,
        private readonly int $totalMinor,
        private readonly string $providerReference,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'order.paid';
    }

    public function aggregateId(): int
    {
        return $this->orderId;
    }

    /**
     * @return array{order_id: int, buyer_id: int, status: string, currency: string, total_minor: int, provider_reference: string}
     */
    public function payload(): array
    {
        return [
            'order_id'           => $this->orderId,
            'buyer_id'           => $this->buyerId,
            'status'             => 'paid',
            'currency'           => $this->currency,
            'total_minor'        => $this->totalMinor,
            'provider_reference' => $this->providerReference,
        ];
    }
}
