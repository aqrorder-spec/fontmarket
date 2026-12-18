<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Exceptions;

use RuntimeException;

/**
 * Webhook amount/currency does not match the committed order snapshot
 * (PAY-001/PAY-003: verified amounts MUST match the order — a
 * mismatching provider report is rejected, never trusted).
 *
 * @covers PAY-001 PAY-003
 */
final class AmountMismatch extends RuntimeException
{
    /**
     * @param array<string, int|string> $expected
     * @param array<string, int|string> $reported
     */
    public static function forWebhook(array $expected, array $reported): self
    {
        return new self(sprintf(
            'Webhook amount/currency mismatch: order snapshot %s vs reported %s.',
            self::describe($expected),
            self::describe($reported),
        ));
    }

    /**
     * @param array<string, int|string> $expected
     * @param array<string, int|string> $reported
     */
    public static function forOrder(array $expected, array $reported): self
    {
        return new self(sprintf(
            'Payment amount/currency mismatch against the order snapshot: %s vs %s.',
            self::describe($expected),
            self::describe($reported),
        ));
    }

    /**
     * @param array<string, int|string> $values
     */
    private static function describe(array $values): string
    {
        return sprintf(
            '%s %s',
            (string) ($values['currency'] ?? '???'),
            (string) ($values['amount_minor'] ?? '?'),
        );
    }
}
