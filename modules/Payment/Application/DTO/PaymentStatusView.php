<?php

declare(strict_types=1);

namespace Modules\Payment\Application\DTO;

/**
 * Latest payment-side status for one order (PaymentStatusQueryInterface
 * result). Readonly ViewModel-safe row; payment status vocabulary is the
 * Payment module's own (PRD §6.6: separate from order status).
 *
 * @covers PAY-005
 */
final class PaymentStatusView
{
    public function __construct(
        public readonly int $orderId,
        public readonly string $provider,
        public readonly string $attemptReference,
        public readonly string $attemptStatus,
        /** Verified transaction status when one exists (e.g. paid); null otherwise. */
        public readonly ?string $transactionStatus,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly ?string $updatedAt,
    ) {
    }

    /** @return array<string, mixed> ViewModel-safe payload */
    public function toArray(): array
    {
        return [
            'order_id'           => $this->orderId,
            'provider'          => $this->provider,
            'attempt_reference'  => $this->attemptReference,
            'attempt_status'    => $this->attemptStatus,
            'transaction_status' => $this->transactionStatus,
            'amount_minor'      => $this->amountMinor,
            'currency'          => $this->currency,
            'updated_at'        => $this->updatedAt,
        ];
    }
}
