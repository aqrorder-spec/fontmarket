<?php

declare(strict_types=1);

namespace Modules\Payment\Application\DTO;

/**
 * Refund bookkeeping view returned by ProcessRefund (PAY-007) — the
 * calling admin surface (wave 6 Admin module) renders it after the
 * permission check it owns.
 *
 * @covers PAY-007
 */
final class RefundView
{
    public function __construct(
        public readonly int $refundId,
        public readonly string $refundRef,
        public readonly int $orderId,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly string $status,
        public readonly ?string $processedAt,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'refund_id'    => $this->refundId,
            'refund_ref'   => $this->refundRef,
            'order_id'     => $this->orderId,
            'amount_minor' => $this->amountMinor,
            'currency'     => $this->currency,
            'status'       => $this->status,
            'processed_at' => $this->processedAt,
        ];
    }
}
