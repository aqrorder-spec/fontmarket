<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Entities;

use InvalidArgumentException;
use Modules\Payment\Domain\Enums\PaymentTransactionStatus;

/**
 * Payment transaction entity (PAY-003/PAY-004; PRD §10.7
 * payment_transactions row): a provider-confirmed money movement.
 *
 * ADR-0028 (audit DB-PAY-001): the row carries its provider id so the
 * UNIQUE (provider, provider_txn_id) index can anchor the provider-transaction
 * identity per provider (the old global single-column unique over-constrained
 * across providers and under-constrained for one).
 *
 * Status verified/failed is set ONLY from a signature-verified webhook
 * (or a reconciliation status inquiry) whose amount and currency
 * matched the order snapshot — never from the browser redirect. The
 * row is immutable after its terminal state; refunds are separate rows
 * (PAY-007).
 *
 * @covers PAY-003 PAY-004 PAY-007
 */
final class PaymentTransaction
{
    private function __construct(
        public readonly ?int $id,
        public readonly int $attemptId,
        public readonly string $provider,
        public readonly ?string $providerTxnId,
        public readonly ?string $providerEventId,
        public readonly int $orderId,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly PaymentTransactionStatus $status,
        public readonly ?string $verifiedAt,
        public readonly ?string $createdAt,
    ) {
        if ($attemptId <= 0 || $orderId <= 0) {
            throw new InvalidArgumentException('PaymentTransaction identity references must be positive.');
        }

        if ($amountMinor < 0) {
            throw new InvalidArgumentException('PaymentTransaction amount_minor must be non-negative.');
        }

        if ($status === PaymentTransactionStatus::VERIFIED && $providerTxnId === null) {
            throw new InvalidArgumentException('A verified transaction must carry its provider_txn_id.');
        }
    }

    /**
     * Verified transaction straight from a first confirming webhook
     * (provider_txn_id + provider_event_id = first verifying event).
     */
    public static function recordVerified(
        int $attemptId,
        string $provider,
        string $providerTxnId,
        ?string $providerEventId,
        int $orderId,
        int $amountMinor,
        string $currency,
        string $verifiedAt,
    ): self {
        return new self(
            id: null,
            attemptId: $attemptId,
            provider: $provider,
            providerTxnId: $providerTxnId,
            providerEventId: $providerEventId,
            orderId: $orderId,
            amountMinor: $amountMinor,
            currency: $currency,
            status: PaymentTransactionStatus::VERIFIED,
            verifiedAt: $verifiedAt,
            createdAt: null,
        );
    }

    /**
     * Failed transaction from a verified failure webhook (no verified_at;
     * the webhook row + logs carry the failure trace).
     */
    public static function recordFailed(
        int $attemptId,
        string $provider,
        string $providerTxnId,
        ?string $providerEventId,
        int $orderId,
        int $amountMinor,
        string $currency,
    ): self {
        return new self(
            id: null,
            attemptId: $attemptId,
            provider: $provider,
            providerTxnId: $providerTxnId,
            providerEventId: $providerEventId,
            orderId: $orderId,
            amountMinor: $amountMinor,
            currency: $currency,
            status: PaymentTransactionStatus::FAILED,
            verifiedAt: null,
            createdAt: null,
        );
    }

    /**
     * Reconciliation seed row (status 'pending'; the reconciliation
     * command later transitions it to verified/failed after a provider
     * status inquiry confirms the outcome).
     */
    public static function recordPending(
        int $attemptId,
        string $provider,
        ?string $providerTxnId,
        int $orderId,
        int $amountMinor,
        string $currency,
    ): self {
        return new self(
            id: null,
            attemptId: $attemptId,
            provider: $provider,
            providerTxnId: $providerTxnId,
            providerEventId: null,
            orderId: $orderId,
            amountMinor: $amountMinor,
            currency: $currency,
            status: PaymentTransactionStatus::PENDING,
            verifiedAt: null,
            createdAt: null,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            attemptId: (int) ($row['attempt_id'] ?? 0),
            provider: (string) ($row['provider'] ?? ''),
            providerTxnId: isset($row['provider_txn_id']) && $row['provider_txn_id'] !== null ? (string) $row['provider_txn_id'] : null,
            providerEventId: isset($row['provider_event_id']) && $row['provider_event_id'] !== null ? (string) $row['provider_event_id'] : null,
            orderId: (int) ($row['order_id'] ?? 0),
            amountMinor: (int) ($row['amount_minor'] ?? 0),
            currency: (string) ($row['currency'] ?? ''),
            status: PaymentTransactionStatus::from((string) ($row['status'] ?? PaymentTransactionStatus::PENDING->value)),
            verifiedAt: isset($row['verified_at']) && $row['verified_at'] !== null ? (string) $row['verified_at'] : null,
            createdAt: isset($row['created_at']) && $row['created_at'] !== null ? (string) $row['created_at'] : null,
        );
    }

    /**
     * Modified copy after a guarded status transition (the caller
     * validated the edge through TransitionGuard on
     * PaymentTransactionStatus::MAP).
     */
    public function withStatus(PaymentTransactionStatus $to): self
    {
        return new self(
            $this->id,
            $this->attemptId,
            $this->provider,
            $this->providerTxnId,
            $this->providerEventId,
            $this->orderId,
            $this->amountMinor,
            $this->currency,
            $to,
            $this->verifiedAt,
            $this->createdAt,
        );
    }

    /** @return array<string, string|int|null> persistable row (status as value) */
    public function toInsertRow(): array
    {
        return [
            'attempt_id'        => $this->attemptId,
            'provider'          => $this->provider,
            'provider_txn_id'   => $this->providerTxnId,
            'provider_event_id' => $this->providerEventId,
            'order_id'          => $this->orderId,
            'amount_minor'      => $this->amountMinor,
            'currency'          => $this->currency,
            'status'            => $this->status->value,
            'verified_at'       => $this->verifiedAt,
        ];
    }

    /** @return array<string, mixed> ViewModel-safe projection */
    public function toArray(): array
    {
        return [
            'id'                => $this->id,
            'attempt_id'        => $this->attemptId,
            'provider'          => $this->provider,
            'provider_txn_id'   => $this->providerTxnId,
            'provider_event_id' => $this->providerEventId,
            'order_id'          => $this->orderId,
            'amount_minor'      => $this->amountMinor,
            'currency'          => $this->currency,
            'status'            => $this->status->value,
            'verified_at'       => $this->verifiedAt,
            'created_at'        => $this->createdAt,
        ];
    }

    /** Raw status string (TransitionGuard input). */
    public function statusValue(): string
    {
        return $this->status->value;
    }
}
