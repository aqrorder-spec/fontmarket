<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Contracts\Gateway;

/**
 * Provider status inquiry answer (PAY-006; PRD §12.2 seam VO).
 *
 * status is the ADAPTER-mapped payment vocabulary (e.g. 'succeeded' |
 * 'pending' | 'failed' | 'expired'); amountMinor/currency let the
 * reconciliation cross-check the report against the attempt before
 * trusting it.
 */
final class PaymentGatewayStatus
{
    public function __construct(
        public readonly string $providerTxnId,
        public readonly string $status,
        public readonly int $amountMinor,
        public readonly string $currency,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'provider_txn_id' => $this->providerTxnId,
            'status'          => $this->status,
            'amount_minor'    => $this->amountMinor,
            'currency'        => $this->currency,
        ];
    }
}
