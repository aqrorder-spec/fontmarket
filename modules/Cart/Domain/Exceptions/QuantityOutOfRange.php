<?php

declare(strict_types=1);

namespace Modules\Cart\Domain\Exceptions;

use RuntimeException;

/**
 * Quantity outside the use-case range (1..QUANTITY_MAX; 0 is the explicit
 * delete signal on the update path, never a stored value).
 *
 * @covers CHK-003
 */
final class QuantityOutOfRange extends RuntimeException
{
    public static function forValue(int $quantity, int $min, int $max): self
    {
        return new self(sprintf(
            'Cart item quantity %d is outside the allowed range %d..%d.',
            $quantity,
            $min,
            $max,
        ));
    }
}
