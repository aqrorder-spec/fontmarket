<?php

declare(strict_types=1);

namespace Modules\Payment\Application\DTO;

use Modules\Payment\Domain\Enums\RefundStatus;

/**
 * Input VO for the shared refund finalization path (P1-RF-02 follow-up
 * — retry & recovery; FinalizeRefundOperation).
 *
 * The caller states the VERIFIED provider answer it holds; the
 * finalizer re-reads the canonical reservation under the F-04 lock
 * order and refuses any disagreement before a single write.
 *
 *   refundRef            — the persisted operation identity (authority);
 *   paymentTransactionId — the F-04 anchor row (locked FIRST);
 *   providerRefundId     — the provider movement id being converged;
 *   to                   — requested/approved → processed|approved|rejected;
 *   expectedAmountMinor / expectedCurrency — the caller-verified
 *                          provider amounts (null when the caller's answer
 *                          carries no amounts, e.g. a POST response — the
 *                          row's own persisted identity then stands);
 *   expectedCustomId     — P1-FIN-RR-04: the provider resource's custom_id
 *                          correlation the caller holds (recovery origin):
 *                          the finalizer refuses it unless it equals the
 *                          row's OWN refundRef — the expected LOCAL
 *                          identity carried INTO the finalization boundary,
 *                          never a caller-asserted boolean. Null when the
 *                          caller's answer is not a provider-resource
 *                          recovery (a POST answer, a webhook whose
 *                          ladder already correlated the reference, a
 *                          manual resolution acting on operator evidence);
 *   providerCaptureId    — the movement's original capture (verified
 *                          against the locked transaction when present);
 *   webhookEventId       — the webhook-row lock + disposition anchor
 *                          (webhook origin only);
 *   leaseToken           — the retry worker's fencing claim (retry
 *                          origin only; null for webhook/manual);
 *   origin               — audit traceability: manual | retry | webhook |
 *                          recovery | manual-resolution.
 *
 * @covers PAY-007 P1-RF-02
 */
final class FinalizeRefund
{
    public function __construct(
        public readonly string $refundRef,
        public readonly int $paymentTransactionId,
        public readonly string $providerRefundId,
        public readonly RefundStatus $to,
        public readonly ?int $expectedAmountMinor = null,
        public readonly ?string $expectedCurrency = null,
        public readonly ?string $expectedCustomId = null,
        public readonly ?string $providerCaptureId = null,
        public readonly ?int $webhookEventId = null,
        public readonly ?string $leaseToken = null,
        public readonly string $origin = 'manual',
    ) {
    }
}
