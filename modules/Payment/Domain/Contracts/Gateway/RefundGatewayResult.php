<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Contracts\Gateway;

/**
 * Refund result (PAY-007; PRD §12.2 seam VO).
 *
 * @param string $refundId  provider-side refund id
 * @param string $status    adapter-mapped refund vocabulary:
 *                          'approved' | 'processed' | 'rejected'
 * @param string $rawStatus provider vocabulary, unmapped (adapters translate)
 */
final class RefundGatewayResult
{
    public function __construct(
        public readonly string $refundId,
        public readonly string $status,
        public readonly string $rawStatus,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'refund_id'  => $this->refundId,
            'status'     => $this->status,
            'raw_status' => $this->rawStatus,
        ];
    }
}
