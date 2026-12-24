<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Entities;

use InvalidArgumentException;

/**
 * Refund recovery case (P1-RF-02 follow-up — retry & recovery): the
 * durable, operator-visible landing row for an OPEN refund reservation
 * whose provider outcome could not be resolved automatically —
 * typically "provider idempotency retention expired and the movement id
 * is unknown" (never resolvable by a blind POST) or a contradictory
 * resource identity.
 *
 * The case carries ONLY safe references (spec §WP-3): refundRef, local
 * payment transaction id, provider, capture id, amount, currency,
 * reason code — never raw provider payloads, credentials, or buyer
 * data. Resolution is a SEPARATELY AUTHORIZED command that captures the
 * operator identity and an evidence reference; it converges the SAME
 * reservation through the canonical finalizer under the F-04 anchor and
 * never creates another provider refund.
 *
 * One case per operation (UNIQUE refund_id): an operation recovers at
 * most once — the reservation itself is the financial identity.
 *
 * @covers PAY-007 P1-RF-02
 */
final class RefundRecoveryCase
{
    public const STATUS_OPEN = 'open';

    public const STATUS_RESOLVED = 'resolved';

    public const RESOLUTION_PROCESSED = 'processed';

    public const RESOLUTION_REJECTED = 'rejected';

    /** Reason codes (never free text for the code column). */
    public const REASON_RETENTION_EXPIRED_UNKNOWN_MOVEMENT = 'retention_expired_unknown_movement';

    public const REASON_LOOKUP_UNAVAILABLE = 'lookup_unavailable';

    public const REASON_RESOURCE_CONTRADICTORY = 'resource_contradictory';

    public const REASON_PROVIDER_STATUS_UNRESOLVED = 'provider_status_unresolved';

    public const REASON_MANUAL_HOLD = 'manual_hold';

    /** P2-RR-09: the resource cannot prove the provider-required original-capture identity (missing/blank/malformed/foreign up link). */
    public const REASON_CAPTURE_IDENTITY_MISSING = 'capture_identity_missing';

    public function __construct(
        public readonly ?int $id,
        public readonly int $refundId,
        public readonly string $refundRef,
        public readonly int $paymentTransactionId,
        public readonly int $orderId,
        public readonly string $provider,
        public readonly ?string $providerCaptureId,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly string $reasonCode,
        public readonly string $status,
        public readonly ?string $resolution,
        public readonly ?string $evidenceRef,
        public readonly ?int $resolvedBy,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
        public readonly ?string $resolvedAt,
    ) {
        if ($refundId <= 0 || $paymentTransactionId <= 0 || $orderId <= 0) {
            throw new InvalidArgumentException('RefundRecoveryCase identity references must be positive.');
        }

        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('RefundRecoveryCase amount_minor must be positive.');
        }

        if ($provider === '' || $currency === '' || $reasonCode === '') {
            throw new InvalidArgumentException('RefundRecoveryCase provider/currency/reason code are required.');
        }

        if (! in_array($status, [self::STATUS_OPEN, self::STATUS_RESOLVED], true)) {
            throw new InvalidArgumentException('RefundRecoveryCase status must be open|resolved.');
        }
    }

    /**
     * A fresh open case for one OPEN reservation.
     */
    public static function open(
        int $refundId,
        string $refundRef,
        int $paymentTransactionId,
        int $orderId,
        string $provider,
        ?string $providerCaptureId,
        int $amountMinor,
        string $currency,
        string $reasonCode,
    ): self {
        return new self(
            id: null,
            refundId: $refundId,
            refundRef: $refundRef,
            paymentTransactionId: $paymentTransactionId,
            orderId: $orderId,
            provider: $provider,
            providerCaptureId: $providerCaptureId,
            amountMinor: $amountMinor,
            currency: $currency,
            reasonCode: $reasonCode,
            status: self::STATUS_OPEN,
            resolution: null,
            evidenceRef: null,
            resolvedBy: null,
            createdAt: null,
            updatedAt: null,
            resolvedAt: null,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            refundId: (int) ($row['refund_id'] ?? 0),
            refundRef: (string) ($row['refund_ref'] ?? ''),
            paymentTransactionId: (int) ($row['payment_transaction_id'] ?? 0),
            orderId: (int) ($row['order_id'] ?? 0),
            provider: (string) ($row['provider'] ?? ''),
            providerCaptureId: isset($row['provider_capture_id']) && $row['provider_capture_id'] !== null ? (string) $row['provider_capture_id'] : null,
            amountMinor: (int) ($row['amount_minor'] ?? 0),
            currency: (string) ($row['currency'] ?? ''),
            reasonCode: (string) ($row['reason_code'] ?? ''),
            status: (string) ($row['status'] ?? self::STATUS_OPEN),
            resolution: isset($row['resolution']) && $row['resolution'] !== null ? (string) $row['resolution'] : null,
            evidenceRef: isset($row['evidence_ref']) && $row['evidence_ref'] !== null ? (string) $row['evidence_ref'] : null,
            resolvedBy: isset($row['resolved_by']) && $row['resolved_by'] !== null ? (int) $row['resolved_by'] : null,
            createdAt: isset($row['created_at']) && $row['created_at'] !== null ? (string) $row['created_at'] : null,
            updatedAt: isset($row['updated_at']) && $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
            resolvedAt: isset($row['resolved_at']) && $row['resolved_at'] !== null ? (string) $row['resolved_at'] : null,
        );
    }

    /** @return array<string, string|int|null> persistable row */
    public function toInsertRow(): array
    {
        return [
            'refund_id'               => $this->refundId,
            'refund_ref'              => $this->refundRef,
            'payment_transaction_id'  => $this->paymentTransactionId,
            'order_id'                => $this->orderId,
            'provider'                => $this->provider,
            'provider_capture_id'     => $this->providerCaptureId,
            'amount_minor'            => $this->amountMinor,
            'currency'                => $this->currency,
            'reason_code'             => $this->reasonCode,
            'status'                  => $this->status,
        ];
    }

    /** @return array<string, mixed> ViewModel-safe projection */
    public function toArray(): array
    {
        return [
            'id'                      => $this->id,
            'refund_id'               => $this->refundId,
            'refund_ref'              => $this->refundRef,
            'payment_transaction_id'  => $this->paymentTransactionId,
            'order_id'                => $this->orderId,
            'provider'                => $this->provider,
            'provider_capture_id'     => $this->providerCaptureId,
            'amount_minor'            => $this->amountMinor,
            'currency'                => $this->currency,
            'reason_code'             => $this->reasonCode,
            'status'                  => $this->status,
            'resolution'              => $this->resolution,
            'evidence_ref'            => $this->evidenceRef,
            'resolved_by'             => $this->resolvedBy,
            'created_at'              => $this->createdAt,
            'updated_at'              => $this->updatedAt,
            'resolved_at'             => $this->resolvedAt,
        ];
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }
}
