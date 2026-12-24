<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Exceptions;

use RuntimeException;

/**
 * The finalization identity check refused a transition (P1-RF-02
 * follow-up — retry & recovery; the shared FinalizeRefundOperation
 * seam): the provider movement being converged onto an OPEN refund
 * reservation disagrees with the persisted operation identity —
 * provider, payment transaction, original capture, provider movement
 * id, amount, or currency.
 *
 * NEVER a mutation: the caller treats the outcome as a visible
 * unmatched/held case (the webhook lane's payment.refund_unmatched arm;
 * the recovery lane's held/contradictory arm) — nothing converges onto
 * a reservation it does not exactly belong to, and no reservation is
 * guessed into a terminal state by an agreeing amount alone.
 *
 * @covers PAY-007 P1-RF-02
 */
final class RefundCorrelationMismatch extends RuntimeException
{
    public static function forReason(string $reason, string $refundRef): self
    {
        return new self(sprintf(
            'Refund %s correlation refused (%s) — the movement does not exactly match the persisted operation.',
            $refundRef,
            $reason,
        ));
    }
}
