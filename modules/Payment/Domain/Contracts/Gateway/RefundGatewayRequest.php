<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Contracts\Gateway;

use InvalidArgumentException;

/**
 * Refund request payload (PAY-007; PRD §12.2 seam VO).
 *
 * P1-RF-02 (financial P1 follow-up, Batch B): the request carries the
 * refund OPERATION identity —
 *
 *   providerTxnId points at the ORIGINAL verified transaction; the
 *   refund is a separate movement derived from it;
 *
 *   refundRef is the marketplace refund-operation reference (persisted
 *   with the reservation BEFORE any provider I/O);
 *
 *   providerRequestId is the provider idempotency key FOR THIS
 *   OPERATION — deterministically derived from refundRef
 *   ("refund-" + refundRef, see deriveProviderRequestId()). The same
 *   operation re-derives the SAME key on every retry; two distinct
 *   operations NEVER share one key even when capture and amount are
 *   identical (the P1 defect: amount-derived keys collided).
 */
final class RefundGatewayRequest
{
    public function __construct(
        public readonly string $providerTxnId,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly string $reason,
        public readonly string $refundRef,
        public readonly string $providerRequestId,
    ) {
    }

    /**
     * The documented deterministic derivation (ADR-0033): the provider
     * idempotency key is "refund-" + refundRef — a PURE FUNCTION of the
     * persisted operation reference, so any retry of a reservation
     * re-derives its own key after arbitrary time, and distinct
     * operations get distinct keys by construction. No column, no
     * randomness, no amount involvement.
     */
    public static function deriveProviderRequestId(string $refundRef): string
    {
        if ($refundRef === '' || preg_match('/^RF-[0-9A-Za-z]{22}$/', $refundRef) !== 1) {
            throw new InvalidArgumentException('The provider request key derives from a valid refundRef ("RF-" + 22 base62 chars).');
        }

        return 'refund-' . $refundRef;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'provider_txn_id'      => $this->providerTxnId,
            'amount_minor'          => $this->amountMinor,
            'currency'              => $this->currency,
            'reason'                => $this->reason,
            'refund_ref'            => $this->refundRef,
            'provider_request_id'   => $this->providerRequestId,
        ];
    }
}
