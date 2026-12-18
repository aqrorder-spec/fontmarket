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
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'provider_event_id' => $this->providerEventId,
            'provider_txn_id'   => $this->providerTxnId,
            'event_kind'        => $this->eventKind,
            'amount_minor'      => $this->amountMinor,
            'currency'          => $this->currency,
            'order_reference'   => $this->orderReference,
        ];
    }
}
