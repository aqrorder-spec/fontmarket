<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Entities;

use DateTimeImmutable;
use Modules\Finance\Domain\Enums\PayoutRequestStatus;

/**
 * Payout request (FIN-004/005; invariants 10/13): the workflow aggregate
 * requested → approved|rejected → processed|failed. All status changes go
 * through domain use cases guarded by PayoutRequestStatus::MAP.
 *
 * @covers FIN-004 FIN-005
 */
final class PayoutRequest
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
        public readonly ?DateTimeImmutable $createdAt,
        public readonly ?DateTimeImmutable $updatedAt,
        public readonly ?DateTimeImmutable $processedAt,
    ) {
    }

    /**
     * New, not-yet-persisted payout request in 'requested' state.
     */
    public static function new(
        string $payoutRef,
        int $creatorId,
        int $amountMinor,
        string $currency,
        int $requestedBy,
        string $reason = '',
        ?DateTimeImmutable $createdAt = null,
    ): self {
        if ($amountMinor <= 0) {
            throw new \InvalidArgumentException('Payout amount must be positive minor units.');
        }

        return new self(
            0,
            $payoutRef,
            $creatorId,
            $amountMinor,
            $currency,
            PayoutRequestStatus::Requested->value,
            $requestedBy,
            null,
            $reason === '' ? null : $reason,
            null,
            $createdAt,
            $createdAt,
            null,
        );
    }

    /** Clone with a new status (guarded by the use case, not here). */
    public function withStatus(string $status, ?DateTimeImmutable $at = null): self
    {
        PayoutRequestStatus::assertValid($status);

        return new self(
            $this->id,
            $this->payoutRef,
            $this->creatorId,
            $this->amountMinor,
            $this->currency,
            $status,
            $this->requestedBy,
            $this->approvedBy,
            $this->reason,
            $this->providerRef,
            $this->createdAt,
            $at ?? $this->updatedAt,
            in_array($status, [PayoutRequestStatus::Processed->value, PayoutRequestStatus::Failed->value], true)
                ? ($at ?? $this->updatedAt)
                : $this->processedAt,
        );
    }

    /** Clone with the approver id (set on the requested→approved step). */
    public function withApprovedBy(int $approvedBy, ?DateTimeImmutable $at = null): self
    {
        return new self(
            $this->id,
            $this->payoutRef,
            $this->creatorId,
            $this->amountMinor,
            $this->currency,
            $this->status,
            $this->requestedBy,
            $approvedBy,
            $this->reason,
            $this->providerRef,
            $this->createdAt,
            $at ?? $this->updatedAt,
            $this->processedAt,
        );
    }

    /** Clone with a provider reference (set when the transfer is sent). */
    public function withProviderRef(?string $providerRef, ?DateTimeImmutable $at = null): self
    {
        return new self(
            $this->id,
            $this->payoutRef,
            $this->creatorId,
            $this->amountMinor,
            $this->currency,
            $this->status,
            $this->requestedBy,
            $this->approvedBy,
            $this->reason,
            $providerRef,
            $this->createdAt,
            $at ?? $this->updatedAt,
            $this->processedAt,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) ($row['id'] ?? 0),
            (string) ($row['payout_ref'] ?? ''),
            (int) ($row['creator_id'] ?? 0),
            (int) ($row['amount_minor'] ?? 0),
            (string) ($row['currency'] ?? ''),
            (string) ($row['status'] ?? PayoutRequestStatus::Requested->value),
            (int) ($row['requested_by'] ?? 0),
            isset($row['approved_by']) && $row['approved_by'] !== null ? (int) $row['approved_by'] : null,
            isset($row['reason']) && $row['reason'] !== null ? (string) $row['reason'] : null,
            isset($row['provider_ref']) && $row['provider_ref'] !== null ? (string) $row['provider_ref'] : null,
            isset($row['created_at']) && $row['created_at'] !== null
                ? new DateTimeImmutable((string) $row['created_at']) : null,
            isset($row['updated_at']) && $row['updated_at'] !== null
                ? new DateTimeImmutable((string) $row['updated_at']) : null,
            isset($row['processed_at']) && $row['processed_at'] !== null
                ? new DateTimeImmutable((string) $row['processed_at']) : null,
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
            'created_at'   => $this->createdAt?->format('Y-m-d H:i:s'),
            'processed_at' => $this->processedAt?->format('Y-m-d H:i:s'),
        ];
    }
}
