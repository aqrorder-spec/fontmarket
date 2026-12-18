<?php

declare(strict_types=1);

namespace Modules\Order\Domain\Exceptions;

use RuntimeException;

/**
 * Unknown order id / order number (404 semantics on read paths).
 *
 * @covers PAY-001
 */
final class OrderNotFound extends RuntimeException
{
    public static function forId(int $id): self
    {
        return new self(sprintf('Order #%d was not found.', $id));
    }

    public static function forNumber(string $orderNumber): self
    {
        return new self(sprintf('Order "%s" was not found.', $orderNumber));
    }
}
