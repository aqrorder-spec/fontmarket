<?php

declare(strict_types=1);

namespace Modules\Payment\Application\DTO;

/**
 * Payment initiation command payload (Checkout → Payment; PAY-001).
 * Amounts are the SERVER-side order snapshot values — re-verified inside
 * the Payment module against OrderSnapshotQueryInterface; a mismatching
 * payload is rejected, never trusted.
 *
 * @covers PAY-001
 */
final class InitiatePaymentRequest
{
    public function __construct(
        public readonly int $orderId,
        public readonly string $orderNumber,
        public readonly int $buyerId,
        public readonly int $amountMinor,
        public readonly string $currency,
        /** Buyer landing after provider redirect (browser success URL is NOT proof of payment — PRD §6.6). */
        public readonly string $returnUrl,
        /** Optional cancel/abort landing. */
        public readonly ?string $cancelUrl,
        /** Checkout-generated idempotency key (UNIQUE per payment attempt burst). */
        public readonly string $idempotencyKey,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'order_id'        => $this->orderId,
            'order_number'    => $this->orderNumber,
            'buyer_id'        => $this->buyerId,
            'amount_minor'    => $this->amountMinor,
            'currency'        => $this->currency,
            'return_url'      => $this->returnUrl,
            'cancel_url'      => $this->cancelUrl,
            'idempotency_key' => $this->idempotencyKey,
        ];
    }
}
