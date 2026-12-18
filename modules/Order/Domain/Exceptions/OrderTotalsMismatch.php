<?php

declare(strict_types=1);

namespace Modules\Order\Domain\Exceptions;

use RuntimeException;

/**
 * PlaceOrderRequest arithmetic failed re-validation (invariant 4 — totals
 * are server-computed by Checkout and re-validated here before persistence;
 * a tampered or inconsistent payload is rejected, never trusted).
 *
 * Raised for: order total != subtotal - discount + fee + tax; per-line
 * total != (unit - discount + fee) * quantity; sum(line gross) != subtotal;
 * negative amounts anywhere; empty item lists; unusable currency/amount
 * pairs (Common\Money\Money floor).
 *
 * @covers PAY-001 CHK-003 CHK-004
 */
final class OrderTotalsMismatch extends RuntimeException
{
    public static function orderTotal(int $subtotal, int $discount, int $fee, int $tax, int $total): self
    {
        return new self(sprintf(
            'Order total %d does not equal subtotal - discount + fee + tax (%d - %d + %d + %d = %d).',
            $total,
            $subtotal,
            $discount,
            $fee,
            $tax,
            $subtotal - $discount + $fee + $tax,
        ));
    }

    public static function lineTotal(int $itemIndex, int $unitPrice, int $discount, int $fee, int $quantity, int $total): self
    {
        return new self(sprintf(
            'Item #%d total %d does not equal (unit - discount + fee) * quantity (%d - %d + %d) * %d = %d.',
            $itemIndex,
            $total,
            $unitPrice,
            $discount,
            $fee,
            $quantity,
            ($unitPrice - $discount + $fee) * $quantity,
        ));
    }

    public static function subtotal(int $expected, int $actual): self
    {
        return new self(sprintf(
            'Subtotal %d does not equal the sum of line gross amounts %d.',
            $actual,
            $expected,
        ));
    }

    public static function negativeAmount(string $field, int $value): self
    {
        return new self(sprintf('Amount "%s" must be non-negative, got %d.', $field, $value));
    }

    public static function emptyItems(): self
    {
        return new self('An order must contain at least one item.');
    }

    public static function quantity(int $itemIndex, int $quantity): self
    {
        return new self(sprintf('Item #%d quantity must be at least 1, got %d.', $itemIndex, $quantity));
    }

    public static function unusableMoney(string $reason): self
    {
        return new self(sprintf('Money sanity check failed: %s', $reason));
    }
}
