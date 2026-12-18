<?php

declare(strict_types=1);

namespace Modules\Checkout\Application\DTO;

/**
 * Result of ConfirmCheckout (CHK-003/CHK-004): the placed order's
 * identity, the payment redirect URL to hand the browser (null when the
 * provider flow needs no redirect — never null with the MVP fake
 * adapter), the resulting session status, and the Order module's
 * replay/creation flag (a replayed result is a SUCCESS — the original
 * order simply comes back; CHK-004).
 *
 * @covers CHK-003 CHK-004
 */
final class ConfirmCheckoutResult
{
    public function __construct(
        public readonly string $orderNumber,
        public readonly int $orderId,
        public readonly ?string $paymentRedirectUrl,
        public readonly string $status,
        public readonly string $orderStatus,
        public readonly bool $replayed,
    ) {
    }

    /**
     * @return array<string, mixed> ViewModel-safe payload
     */
    public function toArray(): array
    {
        return [
            'order_number'       => $this->orderNumber,
            'order_id'          => $this->orderId,
            'payment_redirect_url' => $this->paymentRedirectUrl,
            'status'            => $this->status,
            'order_status'      => $this->orderStatus,
            'replayed'          => $this->replayed,
        ];
    }
}
