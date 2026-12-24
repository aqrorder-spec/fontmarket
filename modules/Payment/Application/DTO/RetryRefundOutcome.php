<?php

declare(strict_types=1);

namespace Modules\Payment\Application\DTO;

use Modules\Payment\Application\DTO\RefundView;

/**
 * Typed outcome of the same-operation refund retry command (P1-RF-02
 * follow-up — retry & recovery; WP-1). The outcome vocabulary is part
 * of the command's contract:
 *
 *   retried             — the exact POST was replayed inside the open
 *                          idempotency window and settled through the
 *                          canonical finalizer;
 *   recovered            — a KNOWN movement was GET-reconciled and
 *                          converged (no POST was ever sent);
 *   unresolved           — the provider answered an unknown status; the
 *                          reservation stays OPEN with the movement
 *                          anchored (never a terminal guess);
 *   already-closed      — the operation is terminal; the committed view
 *                          is returned with ZERO provider I/O;
 *   already-in-progress  — another worker holds the live lease; NOTHING
 *                          was sent (no provider call);
 *   manual-review       — no safe automatic action exists (expired
 *                          idempotency window with an unknown movement,
 *                          contradictory resource, or a provider with no
 *                          documented retention); a durable
 *                          refund_recovery_cases row is open for the
 *                          operator and the reservation still holds its
 *                          cap;
 *   refused              — the operation identity is not retryable as
 *                          asked (unknown reference, missing anchor,
 *                          unsupported posture);
 *   unavailable          — a transport/ambiguous provider failure: the
 *                          reservation stays OPEN (never 'rejected' on a
 *                          timeout), the lease was released, retry later.
 *
 * @covers PAY-007 P1-RF-02
 */
final class RetryRefundOutcome
{
    public const RETRIED = 'retried';

    public const RECOVERED = 'recovered';

    public const UNRESOLVED = 'unresolved';

    public const ALREADY_CLOSED = 'already-closed';

    public const ALREADY_IN_PROGRESS = 'already-in-progress';

    public const MANUAL_REVIEW = 'manual-review';

    public const REFUSED = 'refused';

    public const UNAVAILABLE = 'unavailable';

    public function __construct(
        public readonly string $outcome,
        public readonly ?RefundView $view = null,
        public readonly ?string $reason = null,
    ) {
    }

    public static function retried(RefundView $view): self
    {
        return new self(self::RETRIED, $view);
    }

    public static function recovered(RefundView $view): self
    {
        return new self(self::RECOVERED, $view);
    }

    public static function unresolved(RefundView $view): self
    {
        return new self(self::UNRESOLVED, $view);
    }

    public static function alreadyClosed(RefundView $view): self
    {
        return new self(self::ALREADY_CLOSED, $view);
    }

    public static function alreadyInProgress(string $leaseExpiresAt): self
    {
        return new self(self::ALREADY_IN_PROGRESS, null, 'lease expires at ' . $leaseExpiresAt);
    }

    public static function manualReview(string $reason): self
    {
        return new self(self::MANUAL_REVIEW, null, $reason);
    }

    public static function refused(string $reason): self
    {
        return new self(self::REFUSED, null, $reason);
    }

    public static function unavailable(string $reason): self
    {
        return new self(self::UNAVAILABLE, null, $reason);
    }
}
