<?php

declare(strict_types=1);

namespace Modules\Finance\Application\DTO;

use Modules\Finance\Domain\Entities\PayoutRequest;

/**
 * Read-model of a payout request for creator/admin surfaces (FIN-004/005).
 *
 * @covers FIN-004 FIN-005
 */
final class PayoutView
{
    public function __construct(
        public readonly int $id,
        public readonly string $payoutRef,
        public readonly int $creatorId,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly string $status,
        public readonly int $requestedBy,
        public readonly ?int $approvedBy,
        public readonly ?string $reason,
        public readonly ?string $providerRef,
        public readonly ?string $createdAt,
        public readonly ?string $processedAt,
    ) {
    }

    public static function fromEntity(PayoutRequest $request, ?int $id = null): self
    {
        return new self(
            $id ?? $request->id,
            $request->payoutRef,
            $request->creatorId,
            $request->amountMinor,
            $request->currency,
            $request->status,
            $request->requestedBy,
            $request->approvedBy,
            $request->reason,
            $request->providerRef,
            $request->createdAt?->format('Y-m-d H:i:s'),
            $request->processedAt?->format('Y-m-d H:i:s'),
        );
    }

    /** @return array<string, mixed> ViewModel-safe payload */
    public function toArray(): array
    {
        return [
            'id'           => $this->id,
            'payout_ref'   => $this->payoutRef,
            'creator_id'   => $this->creatorId,
            'amount_minor' => $this->amountMinor,
            'currency'     => $this->currency,
            'status'       => $this->status,
            'requested_by' => $this->requestedBy,
            'approved_by'  => $this->approvedBy,
            'reason'       => $this->reason,
            'provider_ref' => $this->providerRef,
            'created_at'   => $this->createdAt,
            'processed_at' => $this->processedAt,
        ];
    }
}
