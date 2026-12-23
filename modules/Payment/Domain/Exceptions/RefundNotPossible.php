<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Exceptions;

use RuntimeException;

/**
 * The refund cannot be processed (PAY-007): no verified transaction for
 * the order, refund amount exceeds the paid total, non-positive amount,
 * or a non-refundable order state. The original transaction stays
 * untouched in every case.
 *
 * @covers PAY-007
 */
final class RefundNotPossible extends RuntimeException
{
    public static function forMissingTransaction(int $orderId): self
    {
        return new self(sprintf(
            'Order #%d carries no verified payment transaction to refund.',
            $orderId,
        ));
    }

    public static function forState(int $orderId, string $status): self
    {
        return new self(sprintf(
            'Order #%d is "%s" — only paid/partially_refunded orders may be refunded.',
            $orderId,
            $status,
        ));
    }

    public static function forAmount(int $amountMinor, int $paidMinor): self
    {
        return new self(sprintf(
            'Refund amount %d exceeds the paid total %d.',
            $amountMinor,
            $paidMinor,
        ));
    }

    /**
     * Cumulative-refund bound (audit PAY-002, wave 3): the new refund
     * would push the transaction's non-rejected refund total past the
     * paid amount — over-refunding is impossible by construction.
     */
    public static function forCumulativeOverRefund(int $amountMinor, int $refundedMinor, int $paidMinor): self
    {
        return new self(sprintf(
            'Refund amount %d plus the already-refunded %d exceeds the paid total %d.',
            $amountMinor,
            $refundedMinor,
            $paidMinor,
        ));
    }
}
