<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The manual-review recovery case could NOT be durably confirmed
 * (P1-FIN-RR-02, financial P1 remediation — durable recovery case).
 *
 * Thrown by the retry/recovery lane when opening the durable
 * refund_recovery_cases row fails for anything OTHER than a verified
 * idempotent duplicate: a connection/transaction failure, a foreign-key
 * violation, a commit refusal, or a unique conflict whose existing row
 * cannot be VERIFIED as this operation's own still-open case.
 *
 * The operation is a FAILURE — never a reported manual-review success,
 * never an audit row claiming the case was opened (P1-FIN-RR-02's core
 * invariant: a manual review exists only when the case row verifiably
 * exists). The cause is chained for the log/CLI; the message carries only
 * safe driver text — no credentials, no provider secrets.
 *
 * @covers PAY-007 P1-FIN-RR-02
 */
final class RecoveryCasePersistenceFailed extends RuntimeException
{
    public static function forFailure(string $refundRef, Throwable $cause): self
    {
        return new self(sprintf(
            'Refund %s manual-review case could NOT be persisted (the manual-review outcome is NOT confirmed): %s',
            $refundRef,
            $cause->getMessage(),
        ), 0, $cause);
    }

    public static function forUnverifiableDuplicate(string $refundRef, string $detail): self
    {
        return new self(sprintf(
            'Refund %s hit a unique conflict, but the existing recovery case could not be VERIFIED as this operation\'s own open case (%s) — route to reconciliation; never an assumed duplicate.',
            $refundRef,
            $detail,
        ));
    }

    public static function forAlreadyResolved(string $refundRef, string $resolution, ?string $resolvedAt): self
    {
        return new self(sprintf(
            'Refund %s already carries a RESOLVED recovery case (resolution "%s" at %s) while the reservation is still open — the state is inconsistent and needs reconciliation, not a new manual-review success.',
            $refundRef,
            $resolution,
            $resolvedAt ?? 'unknown time',
        ));
    }
}
