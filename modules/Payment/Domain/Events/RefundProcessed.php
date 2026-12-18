<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Refund processed event (PAY-007; PRD §8.4). Emitted when funds have
 * been returned (refund status processed — via ProcessRefund's
 * provider confirmation or a verified refund_processed webhook); the
 * original transaction row is never deleted or rewritten.
 *
 * Payload contract (schema v1):
 *   ['refund_ref' => string, 'order_id' => int, 'amount_minor' => int,
 *    'currency' => string]
 *
 * Cross-module consumer: Finance (wave 5) derives the ledger
 * adjustment/reversal entry from this event — the refund is booked as a
 * SEPARATE transaction (PAY-007); the ledger itself is Finance-owned
 * (ADR: no module writes another module's tables), this event payload
 * is the seam.
 *
 * @covers PAY-007
 */
final class RefundProcessed extends DomainEvent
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
        return 'finance.refund_processed';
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
