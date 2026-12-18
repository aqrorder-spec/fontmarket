<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Contracts\Gateway;

/**
 * Payment session creation payload (PAY-002; PRD §12.2 seam VO).
 *
 * Amounts are the SERVER-side verified order values (PAY-001): the
 * caller re-checked them against the order snapshot before building
 * this request, and the adapter forwards exactly these numbers.
 */
final class PaymentGatewayRequest
{
    /**
     * @param string      $orderNumber   public order reference shown to the buyer
     * @param int         $amountMinor   minor units, verified against the order snapshot
     * @param string      $currency      ISO-4217
     * @param string      $returnUrl    buyer landing after the provider redirect
     * @param string|null $cancelUrl    optional abort landing
     * @param string      $idempotencyKey checkout-side key; adapters SHOULD
     *                                   deduplicate provider sessions under it
     */
    public function __construct(
        public readonly int $orderId,
        public readonly string $orderNumber,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly string $returnUrl,
        public readonly ?string $cancelUrl,
        public readonly string $idempotencyKey,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'order_id'        => $this->orderId,
            'order_number'   => $this->orderNumber,
            'amount_minor'    => $this->amountMinor,
            'currency'        => $this->currency,
            'return_url'      => $this->returnUrl,
            'cancel_url'      => $this->cancelUrl,
            'idempotency_key' => $this->idempotencyKey,
        ];
    }
}
