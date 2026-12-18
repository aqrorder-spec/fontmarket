<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Contracts\Gateway;

/**
 * Refund request payload (PAY-007; PRD §12.2 seam VO).
 *
 * providerTxnId points at the ORIGINAL verified transaction; the
 * refund is a separate movement derived from it.
 */
final class RefundGatewayRequest
{
    public function __construct(
        public readonly string $providerTxnId,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly string $reason,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'provider_txn_id' => $this->providerTxnId,
            'amount_minor'    => $this->amountMinor,
            'currency'        => $this->currency,
            'reason'          => $this->reason,
        ];
    }
}
