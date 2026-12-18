<?php

declare(strict_types=1);

namespace Modules\Checkout\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Checkout session initiated (CHK-001/CHK-002; PRD §8.4). Emitted by
 * InitiateCheckout when the validated-cart snapshot row is committed;
 * appended to the outbox INSIDE the same database transaction as the
 * insert (invariant 15).
 *
 * Payload contract (schema v1):
 *   ['session_ref' => string, 'buyer_id' => int, 'total_minor' => int,
 *    'currency' => string, 'item_count' => int]
 *
 * Cross-module consumers: Analytics (checkout funnel), Notification
 * (buyer reminders inside the payment window). Checkout itself only
 * emits — never subscribes (PRD §8.3).
 *
 * @covers CHK-001 CHK-002
 */
final class CheckoutStarted extends DomainEvent
{
    public function __construct(
        private readonly string $sessionRef,
        private readonly int $buyerId,
        private readonly int $totalMinor,
        private readonly string $currency,
        private readonly int $itemCount,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'checkout.started';
    }

    public function aggregateId(): int|string
    {
        return $this->sessionRef;
    }

    /**
     * @return array{session_ref: string, buyer_id: int, total_minor: int, currency: string, item_count: int}
     */
    public function payload(): array
    {
        return [
            'session_ref' => $this->sessionRef,
            'buyer_id'    => $this->buyerId,
            'total_minor' => $this->totalMinor,
            'currency'    => $this->currency,
            'item_count'  => $this->itemCount,
        ];
    }
}
