<?php

declare(strict_types=1);

namespace Tests\Support\Checkout;

use Modules\Payment\Application\Contracts\PaymentStatusQueryInterface;
use Modules\Payment\Application\DTO\PaymentStatusView;

/**
 * Test double for the FROZEN Payment module status seam consumed by
 * Checkout (PaymentStatusQueryInterface — PRD §8.3 read contract): a
 * per-order status map (absent order ids resolve to null, matching the
 * real seam's "no attempt yet" contract).
 */
final class FakePaymentStatusQuery implements PaymentStatusQueryInterface
{
    /** @param array<int, PaymentStatusView> $statusByOrder keyed by order id */
    public function __construct(private readonly array $statusByOrder = [])
    {
    }

    public function statusForOrder(int $orderId): ?PaymentStatusView
    {
        return $this->statusByOrder[$orderId] ?? null;
    }

    /**
     * Convenience fixture builder for one status view.
     */
    public static function view(int $orderId, string $attemptStatus = 'pending', ?string $transactionStatus = null): PaymentStatusView
    {
        return new PaymentStatusView(
            $orderId,
            'fake',
            sprintf('PAY-FAKE-ATTEMPT-%04d', $orderId),
            $attemptStatus,
            $transactionStatus,
            4500,
            'USD',
            '2026-12-18 12:30:00',
        );
    }
}
