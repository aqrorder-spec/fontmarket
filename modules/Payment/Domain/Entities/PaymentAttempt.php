<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Entities;

use InvalidArgumentException;
use Modules\Payment\Domain\Enums\PaymentAttemptStatus;

/**
 * Payment attempt entity (PAY-001/PAY-002; PRD §10.7 payment_attempts
 * row): one initiation of a payment session for an order.
 *
 * Amounts/identity are IMMUTABLE after insert — only the status
 * (through application commands + TransitionGuard) ever changes.
 * Datetimes are raw 'Y-m-d H:i:s' strings (pure PHP entity, no CI4
 * dependencies; repositories hydrate/persist).
 *
 * @covers PAY-001 PAY-002
 */
final class PaymentAttempt
{
    public const REFERENCE_PREFIX = 'PA-';

    public const REFERENCE_PATTERN = '/^PA-[0-9A-Za-z]{22}$/';

    private function __construct(
        public readonly ?int $id,
        public readonly string $attemptRef,
        public readonly int $orderId,
        public readonly string $provider,
        public readonly ?string $providerReference,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly PaymentAttemptStatus $status,
        public readonly ?string $redirectUrl,
        public readonly string $returnUrl,
        public readonly ?string $cancelUrl,
        public readonly string $idempotencyKey,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
        public readonly ?string $expiresAt,
    ) {
        if ($orderId <= 0) {
            throw new InvalidArgumentException('PaymentAttempt order_id must be positive.');
        }

        if ($amountMinor < 0) {
            throw new InvalidArgumentException('PaymentAttempt amount_minor must be non-negative.');
        }

        if (preg_match(self::REFERENCE_PATTERN, $attemptRef) !== 1) {
            throw new InvalidArgumentException('PaymentAttempt attempt_ref must be "PA-" + 22 base62 chars.');
        }

        if ($returnUrl === '') {
            throw new InvalidArgumentException('PaymentAttempt return_url is required.');
        }
    }

    /**
     * New attempt at initiation time (status 'initiated').
     *
     * $providerReference is the provider-side session reference the
     * gateway returned at creation time (PaymentGatewayResult->reference;
     * session-18: NULL only for legacy rows — the column exists so
     * reconciliation (PAY-006) can inquire statusFor without parsing
     * provider redirect URLs).
     */
    public static function initiate(
        string $attemptRef,
        int $orderId,
        string $provider,
        int $amountMinor,
        string $currency,
        ?string $redirectUrl,
        string $returnUrl,
        ?string $cancelUrl,
        string $idempotencyKey,
        ?string $expiresAt,
        ?string $providerReference = null,
    ): self {
        return new self(
            id: null,
            attemptRef: $attemptRef,
            orderId: $orderId,
            provider: $provider,
            providerReference: $providerReference,
            amountMinor: $amountMinor,
            currency: $currency,
            status: PaymentAttemptStatus::INITIATED,
            redirectUrl: $redirectUrl,
            returnUrl: $returnUrl,
            cancelUrl: $cancelUrl,
            idempotencyKey: $idempotencyKey,
            createdAt: null,
            updatedAt: null,
            expiresAt: $expiresAt,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            attemptRef: (string) ($row['attempt_ref'] ?? ''),
            orderId: (int) ($row['order_id'] ?? 0),
            provider: (string) ($row['provider'] ?? ''),
            providerReference: isset($row['provider_reference']) && $row['provider_reference'] !== null
                ? (string) $row['provider_reference']
                : null,
            amountMinor: (int) ($row['amount_minor'] ?? 0),
            currency: (string) ($row['currency'] ?? ''),
            status: PaymentAttemptStatus::from((string) ($row['status'] ?? PaymentAttemptStatus::INITIATED->value)),
            redirectUrl: isset($row['redirect_url']) && $row['redirect_url'] !== null ? (string) $row['redirect_url'] : null,
            returnUrl: (string) ($row['return_url'] ?? ''),
            cancelUrl: isset($row['cancel_url']) && $row['cancel_url'] !== null ? (string) $row['cancel_url'] : null,
            idempotencyKey: (string) ($row['idempotency_key'] ?? ''),
            createdAt: isset($row['created_at']) && $row['created_at'] !== null ? (string) $row['created_at'] : null,
            updatedAt: isset($row['updated_at']) && $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
            expiresAt: isset($row['expires_at']) && $row['expires_at'] !== null ? (string) $row['expires_at'] : null,
        );
    }

    /**
     * Modified copy after a guarded status transition. The caller
     * validated the edge through TransitionGuard on
     * PaymentAttemptStatus::MAP — the entity does not re-check.
     */
    public function withStatus(PaymentAttemptStatus $to): self
    {
        return new self(
            $this->id,
            $this->attemptRef,
            $this->orderId,
            $this->provider,
            $this->providerReference,
            $this->amountMinor,
            $this->currency,
            $to,
            $this->redirectUrl,
            $this->returnUrl,
            $this->cancelUrl,
            $this->idempotencyKey,
            $this->createdAt,
            $this->updatedAt,
            $this->expiresAt,
        );
    }

    /** @return array<string, string|int|null> persistable row (status as value) */
    public function toInsertRow(): array
    {
        return [
            'attempt_ref'        => $this->attemptRef,
            'order_id'           => $this->orderId,
            'provider'           => $this->provider,
            'provider_reference' => $this->providerReference,
            'amount_minor'       => $this->amountMinor,
            'currency'           => $this->currency,
            'status'             => $this->status->value,
            'redirect_url'      => $this->redirectUrl,
            'return_url'        => $this->returnUrl,
            'cancel_url'        => $this->cancelUrl,
            'idempotency_key'   => $this->idempotencyKey,
            'expires_at'        => $this->expiresAt,
        ];
    }

    /** @return array<string, mixed> ViewModel-safe projection */
    public function toArray(): array
    {
        return [
            'id'               => $this->id,
            'attempt_ref'      => $this->attemptRef,
            'order_id'         => $this->orderId,
            'provider'         => $this->provider,
            'provider_reference' => $this->providerReference,
            'amount_minor'     => $this->amountMinor,
            'currency'         => $this->currency,
            'status'           => $this->status->value,
            'redirect_url'     => $this->redirectUrl,
            'return_url'       => $this->returnUrl,
            'cancel_url'       => $this->cancelUrl,
            'idempotency_key'  => $this->idempotencyKey,
            'created_at'       => $this->createdAt,
            'updated_at'       => $this->updatedAt,
            'expires_at'       => $this->expiresAt,
        ];
    }

    /** Raw status string (TransitionGuard input). */
    public function statusValue(): string
    {
        return $this->status->value;
    }
}
