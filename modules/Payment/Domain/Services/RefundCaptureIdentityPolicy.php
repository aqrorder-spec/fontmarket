<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Services;

/**
 * Provider refund-recovery IDENTITY capability policy (P2-RR-09 —
 * financial P2 follow-up, 2026-12-25; docs/plans/
 * 2026-12-25-financial-p2-rr07-rr09-remediation.md; ADR-0036): whether a
 * provider's refund-recovery contract REQUIRES the refund resource to
 * PROVE its original-capture identity before the recovery lane may
 * finalize the operation.
 *
 * PayPal (evidence checked 2026-12-25):
 *   - the refund resource's ONLY documented original-capture
 *     relationship is the `up` link — the official Show-refund-details
 *     sample response carries {"rel":"up","method":"GET",
 *     "href":"https://api-m.paypal.com/v2/payments/captures/{id}"}
 *     (https://developer.paypal.com/api/payments/v2/refunds-get);
 *   - the refund object's documented field list carries NO alternate
 *     authoritative original-capture identity (status, status_details,
 *     id, amount, invoice_id, custom_id, acquirer_reference_number,
 *     note_to_payer, seller_payable_breakdown,
 *     total_refunded_amount, payer, links, create_time, update_time —
 *     https://developer.paypal.com/sdk/payment/v2/definitions/refund);
 *   - the documentation does NOT guarantee the `up` link is always
 *     present ("An array of related HATEOAS links" — no always-present
 *     promise for any rel).
 *
 * The local recovery contract therefore treats the original-capture
 * identity as REQUIRED evidence for PayPal: a resource that cannot
 * prove it (missing, blank, malformed, or foreign up link) routes to
 * durable manual review BEFORE finalization — never an
 * amount/order/request-path inference, never a null capture treated as
 * a match.
 *
 * Every OTHER provider answers FALSE: a PayPal-specific requirement is
 * never imposed blindly on adapters whose provider contract expresses
 * the capture identity differently (the follow-up instruction's
 * constraint #9). A future provider whose recovery contract equally
 * requires the original capture adds itself HERE with the same
 * documented evidence discipline.
 *
 * @covers PAY-007 P2-RR-09
 */
final class RefundCaptureIdentityPolicy
{
    private function __construct(
        private readonly string $provider,
        private readonly bool $recoveryRequiresCaptureIdentity,
    ) {
    }

    /**
     * The per-provider recovery contract: PayPal requires the
     * original-capture proof; unknown and other providers do not.
     */
    public static function forProvider(string $provider): self
    {
        $provider = strtolower(trim($provider));

        return new self($provider, $provider === 'paypal');
    }

    /** TRUE when refund-resource recovery must PROVE the original capture before finalization. */
    public function recoveryRequiresCaptureIdentity(): bool
    {
        return $this->recoveryRequiresCaptureIdentity;
    }
}
