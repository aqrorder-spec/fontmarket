<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Exceptions;

use RuntimeException;

/**
 * The local commit outcome of a provider-created payment session is
 * UNKNOWN (F-01, financial P0 wave): the provider payment exists, the
 * durable phase-A intent row exists, but the phase-B session-record
 * commit could not be confirmed even after one recovery re-run. The
 * initiation must NOT be reported as a normal success — it stays
 * pending reconciliation until the recovery/retry path confirms it.
 *
 * Operational recovery: re-invoke the initiation with the SAME
 * idempotency key (the provider dedups the session; phase B re-records
 * the reference) or run the reconciliation scan, which resolves the
 * attempt by the durable intent row + provider status inquiry.
 *
 * @covers F-01
 */
final class PaymentInitiationAmbiguous extends RuntimeException
{
    /**
     * @param int    $orderId           the order the initiation belongs to
     * @param string $idempotencyKey    stable retry/recovery key (UNIQUE anchor)
     * @param string|null $providerReference the provider session reference, when known
     */
    public static function forUnconfirmedCommit(
        int $orderId,
        string $idempotencyKey,
        ?string $providerReference,
        string $reason,
    ): self {
        return new self(sprintf(
            'Payment initiation for order #%d (idempotency key "%s", provider reference "%s") '
            . 'could not confirm its local commit: %s. The provider payment may exist; '
            . 'retry the initiation with the same key or run payment reconciliation — '
            . 'never re-initiate with a new key.',
            $orderId,
            $idempotencyKey,
            $providerReference ?? '(unknown)',
            $reason,
        ));
    }
}
