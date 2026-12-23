<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Entities;

use InvalidArgumentException;
use Modules\Payment\Domain\Enums\RefundStatus;

/**
 * Refund entity (PAY-007; PRD §10.7 refunds row): a SEPARATE money
 * movement returning funds for a verified transaction.
 *
 * The original payment transaction row is NEVER deleted or rewritten by
 * a refund; the ledger adjustment itself belongs to the Finance module
 * (wave 5), which derives its reversal entry from the
 * finance.refund_processed event payload.
 *
 * @covers PAY-007
 */
final class Refund
{
    public const REFERENCE_PREFIX = 'RF-';

    public const REFERENCE_PATTERN = '/^RF-[0-9A-Za-z]{22}$/';

    private function __construct(
        public readonly ?int $id,
        public readonly string $refundRef,
        public readonly int $paymentTransactionId,
        public readonly int $orderId,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly string $provider,
        public readonly ?string $reason,
        public readonly RefundStatus $status,
        public readonly ?string $providerRefundId,
        public readonly ?int $actorId,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
        public readonly ?string $processedAt,
    ) {
        if ($paymentTransactionId <= 0 || $orderId <= 0) {
            throw new InvalidArgumentException('Refund identity references must be positive.');
        }

        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('Refund amount_minor must be positive.');
        }

        if ($provider === '') {
            throw new InvalidArgumentException('Refund provider must be the parent transaction\'s provider id.');
        }

        if (preg_match(self::REFERENCE_PATTERN, $refundRef) !== 1) {
            throw new InvalidArgumentException('Refund refund_ref must be "RF-" + 22 base62 chars.');
        }
    }

    /**
     * New refund row at request time (status 'requested'; provider = the
     * parent transaction's provider — the refund moves money through the
     * SAME provider the original settlement used, audit PAY-002 wave 3).
     */
    public static function request(
        string $refundRef,
        int $paymentTransactionId,
        int $orderId,
        int $amountMinor,
        string $currency,
        string $provider,
        ?string $reason,
        ?int $actorId,
    ): self {
        return new self(
            id: null,
            refundRef: $refundRef,
            paymentTransactionId: $paymentTransactionId,
            orderId: $orderId,
            amountMinor: $amountMinor,
            currency: $currency,
            provider: $provider,
            reason: $reason,
            status: RefundStatus::REQUESTED,
            providerRefundId: null,
            actorId: $actorId,
            createdAt: null,
            updatedAt: null,
            processedAt: null,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            refundRef: (string) ($row['refund_ref'] ?? ''),
            paymentTransactionId: (int) ($row['payment_transaction_id'] ?? 0),
            orderId: (int) ($row['order_id'] ?? 0),
            amountMinor: (int) ($row['amount_minor'] ?? 0),
            currency: (string) ($row['currency'] ?? ''),
            provider: (string) ($row['provider'] ?? ''),
            reason: isset($row['reason']) && $row['reason'] !== null ? (string) $row['reason'] : null,
            status: RefundStatus::from((string) ($row['status'] ?? RefundStatus::REQUESTED->value)),
            providerRefundId: isset($row['provider_refund_id']) && $row['provider_refund_id'] !== null ? (string) $row['provider_refund_id'] : null,
            actorId: isset($row['actor_id']) && $row['actor_id'] !== null ? (int) $row['actor_id'] : null,
            createdAt: isset($row['created_at']) && $row['created_at'] !== null ? (string) $row['created_at'] : null,
            updatedAt: isset($row['updated_at']) && $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
            processedAt: isset($row['processed_at']) && $row['processed_at'] !== null ? (string) $row['processed_at'] : null,
        );
    }

    /**
     * Modified copy after a guarded status transition (caller validated
     * the edge through TransitionGuard on RefundStatus::MAP).
     */
    public function withStatus(RefundStatus $to, ?string $providerRefundId, ?string $processedAt): self
    {
        return new self(
            $this->id,
            $this->refundRef,
            $this->paymentTransactionId,
            $this->orderId,
            $this->amountMinor,
            $this->currency,
            $this->provider,
            $this->reason,
            $to,
            $providerRefundId ?? $this->providerRefundId,
            $this->actorId,
            $this->createdAt,
            $this->updatedAt,
            $processedAt ?? $this->processedAt,
        );
    }

    /** @return array<string, string|int|null> persistable row (status as value) */
    public function toInsertRow(): array
    {
        return [
            'refund_ref'             => $this->refundRef,
            'payment_transaction_id' => $this->paymentTransactionId,
            'order_id'               => $this->orderId,
            'amount_minor'           => $this->amountMinor,
            'currency'               => $this->currency,
            'provider'               => $this->provider,
            'reason'                 => $this->reason,
            'status'                 => $this->status->value,
            'provider_refund_id'    => $this->providerRefundId,
            'actor_id'               => $this->actorId,
        ];
    }

    /** @return array<string, mixed> ViewModel-safe projection */
    public function toArray(): array
    {
        return [
            'id'                     => $this->id,
            'refund_ref'             => $this->refundRef,
            'payment_transaction_id' => $this->paymentTransactionId,
            'order_id'               => $this->orderId,
            'amount_minor'           => $this->amountMinor,
            'currency'               => $this->currency,
            'provider'               => $this->provider,
            'reason'                 => $this->reason,
            'status'                 => $this->status->value,
            'provider_refund_id'    => $this->providerRefundId,
            'actor_id'               => $this->actorId,
            'created_at'             => $this->createdAt,
            'updated_at'             => $this->updatedAt,
            'processed_at'           => $this->processedAt,
        ];
    }

    /** Raw status string (TransitionGuard input). */
    public function statusValue(): string
    {
        return $this->status->value;
    }
}
