<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Refund approved event (PAY-007; PRD §8.4). Emitted when the provider
 * acknowledges a refund (requested -> approved; the money movement is
 * still in flight — RefundProcessed closes it).
 *
 * Payload contract (schema v1):
 *   ['refund_ref' => string, 'order_id' => int, 'amount_minor' => int,
 *    'currency' => string]
 *
 * Cross-module consumer: Finance (wave 5) derives the reserved reversal
 * entry from this event (PAY-007: refund as a SEPARATE transaction +
 * ledger adjustment — the ledger itself is Finance-owned, this event
 * is the seam).
 *
 * @covers PAY-007
 */
final class RefundApproved extends DomainEvent
{
    public function __construct(
        private readonly string $refundRef,
        private readonly int $orderId,
        private readonly int $amountMinor,
        private readonly string $currency,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'finance.refund_approved';
    }

    public function aggregateId(): string
    {
        return $this->refundRef;
    }

    /**
     * @return array{refund_ref: string, order_id: int, amount_minor: int, currency: string}
     */
    public function payload(): array
    {
        return [
            'refund_ref'   => $this->refundRef,
            'order_id'     => $this->orderId,
            'amount_minor' => $this->amountMinor,
            'currency'     => $this->currency,
        ];
    }
}
