<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Exceptions;

use RuntimeException;

/**
 * The order is not in a payable state for this initiation: missing,
 * not pending_payment, or the idempotency key resolves to a different
 * order (PAY-001: only a pending_payment order with a matching
 * committed snapshot may open an attempt).
 *
 * @covers PAY-001
 */
final class OrderNotPayable extends RuntimeException
{
    public static function forMissingOrder(int $orderId): self
    {
        return new self(sprintf('Order #%d was not found; no payment attempt was created.', $orderId));
    }

    public static function forState(int $orderId, string $status): self
    {
        return new self(sprintf(
            'Order #%d is "%s" — only a pending_payment order may open a payment attempt.',
            $orderId,
            $status,
        ));
    }

    public static function forIdempotencyConflict(int $orderId, int $existingOrderId): self
    {
        return new self(sprintf(
            'Idempotency key already resolves to order #%d, not order #%d; refusing a second attempt.',
            $existingOrderId,
            $orderId,
        ));
    }
}
