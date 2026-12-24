<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Contracts\Gateway;

/**
 * Signature-verified, payload-REDACTED provider event (PAY-003/PAY-005;
 * PRD §12.2 seam VO).
 *
 * rawRedactedPayload is a whitelist-rebuilt sanitized copy (event,
 * transaction, kind, order reference, amount, currency) — the adapter
 * NEVER hands the raw provider body back across the seam. No secrets,
 * no card data, no raw echo (PRD §14.1 L6).
 *
 * Known eventKind values (provider vocabulary mapped by the adapter):
 * 'payment_succeeded' | 'payment_failed' | 'refund_processed' — others
 * are recorded with no state change.
 *
 * P1-RF-02 (financial P1 follow-up, Batch B): refund events carry
 * their identity EXPLICITLY — one field per meaning, never one
 * ambiguous providerTxnId for two different things:
 *
 *   providerRefundId — the provider refund MOVEMENT id (refund
 *     events only; null on payment events);
 *   providerCaptureId — the ORIGINAL capture being refunded (refund
 *     events only; null on payment events);
 *   customId — the provider correlation field content (refund events
 *     only; for our own operations = the marketplace refundRef; null
 *     when the provider carries none — the lane then resolves it
 *     through the refund-resource lookup, NEVER by amount).
 *
 * Payment events keep providerTxnId = the CAPTURE id (unchanged
 * behavior); refund events leave providerTxnId as the movement echo.
 */
final class VerifiedPaymentEvent
{
    public function __construct(
        public readonly string $providerEventId,
        public readonly string $providerTxnId,
        public readonly string $eventKind,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly string $orderReference,
        public readonly string $rawRedactedPayload,
        public readonly ?string $providerRefundId = null,
        public readonly ?string $providerCaptureId = null,
        public readonly ?string $customId = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'provider_event_id'  => $this->providerEventId,
            'provider_txn_id'    => $this->providerTxnId,
            'event_kind'         => $this->eventKind,
            'amount_minor'       => $this->amountMinor,
            'currency'           => $this->currency,
            'order_reference'    => $this->orderReference,
            'provider_refund_id'  => $this->providerRefundId,
            'provider_capture_id' => $this->providerCaptureId,
            'custom_id'          => $this->customId,
        ];
    }
}
