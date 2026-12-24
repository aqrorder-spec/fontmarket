<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Contracts\Gateway;

/**
 * Provider refund RESOURCE projection (P1-RF-02, financial P1 follow-up
 * Batch B; ADR-0033): the answer of the provider-side refund lookup
 * (PayPal: GET /v2/payments/refunds/{refundId}).
 *
 * Distinct identities, never collapsed (the instruction §3.3):
 *   refundId   — the provider refund MOVEMENT id;
 *   customId   — the marketplace operation reference carried in the
 *                refund's custom_id correlation field (null when the
 *                provider carries none);
 *   captureId  — the ORIGINAL capture the movement refunds (from the
 *                refund resource's up link), null when the provider
 *                omits it.
 *
 * P1-RF-02 follow-up (retry & recovery): the resource additionally
 * carries the provider's refund STATUS —
 *
 *   status   — adapter-mapped refund vocabulary:
 *              'processed' (provider says funds moved) |
 *              'approved'  (provider says pending) |
 *              'rejected'  (provider says cancelled/failed) |
 *              'unresolved' (UNKNOWN provider vocabulary — fail closed:
 *              never guessed into a terminal state, the reservation is
 *              held for investigation);
 *   rawStatus — the provider's own vocabulary, unmapped.
 *
 * The lookup exists so a refund webhook that omits the custom reference
 * can still be correlated EXACTLY (by refundRef through customId) — the
 * lane never falls back to matching on amount — and so the recovery
 * workflow can converge a KNOWN movement by resource identity alone
 * without ever issuing a second provider POST.
 */
final class RefundGatewayResource
{
    /** Adapter-mapped vocabulary of a well-formed provider refund resource. */
    public const STATUS_PROCESSED = 'processed';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    /** Unknown provider vocabulary — unresolved, never a terminal guess. */
    public const STATUS_UNRESOLVED = 'unresolved';

    public function __construct(
        public readonly string $refundId,
        public readonly ?string $customId,
        public readonly ?string $captureId,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly string $status,
        public readonly string $rawStatus,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'refund_id'    => $this->refundId,
            'custom_id'    => $this->customId,
            'capture_id'   => $this->captureId,
            'amount_minor' => $this->amountMinor,
            'currency'     => $this->currency,
            'status'       => $this->status,
            'raw_status'   => $this->rawStatus,
        ];
    }
}
