<?php

declare(strict_types=1);

namespace Modules\Checkout\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Checkout confirmed (CHK-003/CHK-004; PRD §8.4): the order was placed
 * through the frozen PlaceOrder seam and the payment attempt was
 * initiated through the frozen InitiatePayment seam. Emitted by
 * ConfirmCheckout after the session row is updated; appended to the
 * outbox INSIDE the same database transaction as the state change
 * (invariant 15).
 *
 * Payload contract (schema v1):
 *   ['session_ref' => string, 'order_id' => int, 'total_minor' => int,
 *    'currency' => string]
 *
 * Cross-module consumers: Analytics (checkout conversion), Notification
 * (buyer payment instructions reminder). Checkout itself only emits —
 * never subscribes (PRD §8.3).
 *
 * @covers CHK-003 CHK-004
 */
final class CheckoutConfirmed extends DomainEvent
{
    public function __construct(
        private readonly string $sessionRef,
        private readonly int $orderId,
        private readonly int $totalMinor,
        private readonly string $currency,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'checkout.confirmed';
    }

    public function aggregateId(): int|string
    {
        return $this->sessionRef;
    }

    /**
     * @return array{session_ref: string, order_id: int, total_minor: int, currency: string}
     */
    public function payload(): array
    {
        return [
            'session_ref' => $this->sessionRef,
            'order_id'    => $this->orderId,
            'total_minor' => $this->totalMinor,
            'currency'    => $this->currency,
        ];
    }
}
