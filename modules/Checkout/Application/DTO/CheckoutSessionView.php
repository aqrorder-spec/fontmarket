<?php

declare(strict_types=1);

namespace Modules\Checkout\Application\DTO;

/**
 * Readonly buyer-facing checkout session view (CHK-001..004) returned by
 * CheckoutSessionQuery::findForBuyer(): the session row facts, the decoded
 * initiation-time cart snapshot, and — once an order exists — the
 * payment-side status resolved through the guarded Payment seam
 * (PAY-005 landing page block).
 *
 * All money fields are integer minor units + CHAR(3) currency (ADR-0010;
 * never floats).
 *
 * @covers CHK-001 CHK-002 CHK-003 CHK-004
 */
final class CheckoutSessionView
{
    /**
     * @param list<array<string, mixed>> $items          decoded snapshot item rows (CartItemView shape)
     * @param array<string, mixed>|null  $paymentStatus PaymentStatusView::toArray() when an order exists
     *                                                   and the Payment module seam resolved, else null
     */
    public function __construct(
        public readonly string $sessionRef,
        public readonly string $status,
        public readonly string $currency,
        public readonly int $subtotalMinor,
        public readonly int $discountMinor,
        public readonly int $feeMinor,
        public readonly int $taxMinor,
        public readonly int $totalMinor,
        public readonly int $itemCount,
        public readonly ?int $orderId,
        public readonly ?string $paymentAttemptRef,
        public readonly ?string $couponCode,
        public readonly ?string $expiresAt,
        public readonly ?string $createdAt,
        public readonly array $items,
        public readonly ?array $paymentStatus,
    ) {
    }

    /**
     * @return array<string, mixed> ViewModel-safe payload
     */
    public function toArray(): array
    {
        return [
            'session_ref'         => $this->sessionRef,
            'status'              => $this->status,
            'currency'            => $this->currency,
            'subtotal_minor'      => $this->subtotalMinor,
            'discount_minor'      => $this->discountMinor,
            'fee_minor'           => $this->feeMinor,
            'tax_minor'           => $this->taxMinor,
            'total_minor'         => $this->totalMinor,
            'item_count'          => $this->itemCount,
            'order_id'            => $this->orderId,
            'payment_attempt_ref' => $this->paymentAttemptRef,
            'coupon_code'         => $this->couponCode,
            'expires_at'          => $this->expiresAt,
            'created_at'          => $this->createdAt,
            'items'               => $this->items,
            'payment_status'      => $this->paymentStatus,
        ];
    }
}
