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
 * P1-FIN-RR-05 (financial re-audit follow-up): a NULL stored token is
 * NOT a wildcard and NOT ownership — an open row whose stored lease
 * token is NULL rejects ANY non-null command token as stale (no retry
 * worker currently owns the operation; an old token never does).
 *
 * NEVER a mutation: the stale worker's result is refused without any
 * provider side effect duplication or state overwrite; the CURRENT
 * owner (or a webhook) owns the convergence. A row that is already
 * TERMINAL answers the committed no-op FIRST — idempotence beats
 * fencing (spec WP-1 #9).
 *
 * @covers PAY-007 P1-RF-02 P1-FIN-RR-05
 */
final class RetryClaimStale extends RuntimeException
{
    /**
     * @param string     $refundRef   the operation's public reference
     * @param string     $workerToken the stale worker's (non-null) claim token
     * @param string|null $rowToken   the locked row's CURRENT stored token — null when no lease is currently held
     */
    public static function forToken(string $refundRef, string $workerToken, ?string $rowToken): self
    {
        return new self($rowToken === null
            ? sprintf(
                'Refund %s carries no current lease token (NULL is not ownership) — this stale worker ("%s") cannot finalize the open operation.',
                $refundRef,
                $workerToken,
            )
            : sprintf(
                'Refund %s is claimed by a newer retry worker ("%s" vs the row\'s "%s") — this stale worker cannot finalize the operation.',
                $refundRef,
                $workerToken,
                $rowToken,
            ));
    }
}
