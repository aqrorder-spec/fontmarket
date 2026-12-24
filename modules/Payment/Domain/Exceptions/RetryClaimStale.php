<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Exceptions;

use RuntimeException;

/**
 * A stale retry worker cannot finalize a reservation it no longer owns
 * (P1-RF-02 follow-up — retry & recovery; the fencing-token invariant):
 * the refund row is still OPEN but carries a DIFFERENT claim token than
 * the worker's — its lease expired and a newer worker reclaimed the
 * operation, or the claim was cleared after a definitive outcome landed.
 *
 * NEVER a mutation: the stale worker's result is refused without any
 * provider side effect duplication or state overwrite; the CURRENT
 * owner (or a webhook) owns the convergence. A row that is already
 * TERMINAL answers the committed no-op FIRST — idempotence beats
 * fencing (spec WP-1 #9).
 *
 * @covers PAY-007 P1-RF-02
 */
final class RetryClaimStale extends RuntimeException
{
    public static function forToken(string $refundRef, string $workerToken, string $rowToken): self
    {
        return new self(sprintf(
            'Refund %s is claimed by a newer retry worker ("%s" vs the row\'s "%s") — this stale worker cannot finalize the operation.',
            $refundRef,
            $workerToken,
            $rowToken,
        ));
    }
}
