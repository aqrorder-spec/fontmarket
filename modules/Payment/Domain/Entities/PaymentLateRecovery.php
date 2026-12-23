<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Entities;

use InvalidArgumentException;

/**
 * Late-payment recovery case (F-02, financial P0 wave): the durable
 * record that the provider captured money AFTER the order became
 * ineligible (expired). The settlement lane NEVER treats such a capture
 * as a normal successful payment — it records the verified provider
 * transaction plus THIS case, and the deterministic recovery workflow
 * (spark payment:late-recovery) resolves it (refund where supported /
 * manual-review disposition).
 *
 * Lifecycle: 'open' -> 'resolved' one-way, resolved exactly once (the
 * conditional repository write enforces it). Idempotency anchors:
 * UNIQUE (provider, provider_txn_id) + UNIQUE (attempt_id) — a repeated
 * webhook or reconciliation run for the same provider movement resolves
 * to the SAME row, never a second case.
 *
 * @covers F-02
 */
final class PaymentLateRecovery
{
    public const STATUS_OPEN     = 'open';
    public const STATUS_RESOLVED = 'resolved';

    private function __construct(
        public readonly ?int $id,
        public readonly int $orderId,
        public readonly int $attemptId,
        public readonly string $provider,
        public readonly string $providerTxnId,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly string $status,
        public readonly ?string $resolutionNote,
        public readonly ?int $resolvedBy,
        public readonly ?string $detectedAt,
        public readonly ?string $resolvedAt,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
    ) {
        if ($orderId <= 0 || $attemptId <= 0) {
            throw new InvalidArgumentException('PaymentLateRecovery order/attempt ids must be positive.');
        }

        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('PaymentLateRecovery amount_minor must be positive (a capture moved money).');
        }

        if ($provider === '' || $providerTxnId === '') {
            throw new InvalidArgumentException('PaymentLateRecovery provider identity is required.');
        }
    }

    /**
     * New case as the settlement lane detects a late capture (status
     * 'open'; amounts from the LOCKED attempt row — the trusted
     * persisted snapshot, never the report alone).
     */
    public static function detect(
        int $orderId,
        int $attemptId,
        string $provider,
        string $providerTxnId,
        int $amountMinor,
        string $currency,
        string $detectedAt,
    ): self {
        return new self(
            id: null,
            orderId: $orderId,
            attemptId: $attemptId,
            provider: $provider,
            providerTxnId: $providerTxnId,
            amountMinor: $amountMinor,
            currency: $currency,
            status: self::STATUS_OPEN,
            resolutionNote: null,
            resolvedBy: null,
            detectedAt: $detectedAt,
            resolvedAt: null,
            createdAt: null,
            updatedAt: null,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            orderId: (int) ($row['order_id'] ?? 0),
            attemptId: (int) ($row['attempt_id'] ?? 0),
            provider: (string) ($row['provider'] ?? ''),
            providerTxnId: (string) ($row['provider_txn_id'] ?? ''),
            amountMinor: (int) ($row['amount_minor'] ?? 0),
            currency: (string) ($row['currency'] ?? ''),
            status: (string) ($row['status'] ?? self::STATUS_OPEN),
            resolutionNote: isset($row['resolution_note']) && $row['resolution_note'] !== null ? (string) $row['resolution_note'] : null,
            resolvedBy: isset($row['resolved_by']) && $row['resolved_by'] !== null ? (int) $row['resolved_by'] : null,
            detectedAt: isset($row['detected_at']) && $row['detected_at'] !== null ? (string) $row['detected_at'] : null,
            resolvedAt: isset($row['resolved_at']) && $row['resolved_at'] !== null ? (string) $row['resolved_at'] : null,
            createdAt: isset($row['created_at']) && $row['created_at'] !== null ? (string) $row['created_at'] : null,
            updatedAt: isset($row['updated_at']) && $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
        );
    }

    /** @return array<string, string|int|null> persistable row (status as value) */
    public function toInsertRow(): array
    {
        return [
            'order_id'        => $this->orderId,
            'attempt_id'      => $this->attemptId,
            'provider'        => $this->provider,
            'provider_txn_id' => $this->providerTxnId,
            'amount_minor'    => $this->amountMinor,
            'currency'        => $this->currency,
            'status'          => $this->status,
            'resolution_note' => $this->resolutionNote,
            'resolved_by'     => $this->resolvedBy,
            'detected_at'     => $this->detectedAt,
            'resolved_at'     => $this->resolvedAt,
        ];
    }

    /** @return array<string, mixed> ViewModel-safe projection */
    public function toArray(): array
    {
        return [
            'id'              => $this->id,
            'order_id'        => $this->orderId,
            'attempt_id'      => $this->attemptId,
            'provider'        => $this->provider,
            'provider_txn_id' => $this->providerTxnId,
            'amount_minor'    => $this->amountMinor,
            'currency'        => $this->currency,
            'status'          => $this->status,
            'resolution_note' => $this->resolutionNote,
            'resolved_by'     => $this->resolvedBy,
            'detected_at'     => $this->detectedAt,
            'resolved_at'     => $this->resolvedAt,
            'created_at'      => $this->createdAt,
            'updated_at'      => $this->updatedAt,
        ];
    }
}
