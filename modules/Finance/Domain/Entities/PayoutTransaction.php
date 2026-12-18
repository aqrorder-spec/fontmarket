<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Entities;

use DateTimeImmutable;
use Modules\Finance\Domain\Enums\PayoutTransactionStatus;

/**
 * Payout provider transfer attempt (FIN-005/006): created by ProcessPayout
 * in 'sent' state; the provider transfer itself is out of scope for the MVP
 * (DEC-006/011 fake provider TBD), so 'sent' rows are reconciled by
 * ReconcilePayouts instead of provider callbacks.
 *
 * @covers FIN-005 FIN-006
 */
final class PayoutTransaction
{
    public function __construct(
        public readonly int $id,
        public readonly int $payoutRequestId,
        public readonly ?string $providerRef,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly string $status,
        public readonly ?DateTimeImmutable $createdAt,
        public readonly ?DateTimeImmutable $updatedAt,
    ) {
    }

    /**
     * New, not-yet-persisted transfer row in 'sent' state.
     */
    public static function new(
        int $payoutRequestId,
        int $amountMinor,
        string $currency,
        ?string $providerRef = null,
        ?DateTimeImmutable $createdAt = null,
    ): self {
        return new self(
            0,
            $payoutRequestId,
            $providerRef,
            $amountMinor,
            $currency,
            PayoutTransactionStatus::Sent->value,
            $createdAt,
            $createdAt,
        );
    }

    /** Clone with a new status (guarded by the use case via the MAP). */
    public function withStatus(string $status, ?DateTimeImmutable $at = null): self
    {
        PayoutTransactionStatus::assertValid($status);

        return new self(
            $this->id,
            $this->payoutRequestId,
            $this->providerRef,
            $this->amountMinor,
            $this->currency,
            $status,
            $this->createdAt,
            $at ?? $this->updatedAt,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) ($row['id'] ?? 0),
            (int) ($row['payout_request_id'] ?? 0),
            isset($row['provider_ref']) && $row['provider_ref'] !== null ? (string) $row['provider_ref'] : null,
            (int) ($row['amount_minor'] ?? 0),
            (string) ($row['currency'] ?? ''),
            (string) ($row['status'] ?? PayoutTransactionStatus::Sent->value),
            isset($row['created_at']) && $row['created_at'] !== null
                ? new DateTimeImmutable((string) $row['created_at']) : null,
            isset($row['updated_at']) && $row['updated_at'] !== null
                ? new DateTimeImmutable((string) $row['updated_at']) : null,
        );
    }

    /** @return array<string, mixed> ViewModel-safe payload */
    public function toArray(): array
    {
        return [
            'id'                => $this->id,
            'payout_request_id' => $this->payoutRequestId,
            'provider_ref'      => $this->providerRef,
            'amount_minor'      => $this->amountMinor,
            'currency'          => $this->currency,
            'status'            => $this->status,
            'created_at'        => $this->createdAt?->format('Y-m-d H:i:s'),
        ];
    }
}
