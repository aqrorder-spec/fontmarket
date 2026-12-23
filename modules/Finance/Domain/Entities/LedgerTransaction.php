<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Entities;

use DateTimeImmutable;
use Modules\Finance\Domain\Enums\LedgerTransactionKind;

/**
 * Ledger transaction: one append row per business fact (settlement /
 * refund adjustment / payout) plus the commission config snapshot at
 * transaction time (FIN-001). Append-only — no update, no delete
 * (invariant 9); corrections are new 'reversal' transactions.
 *
 * ADR-0028 (audit FIN-SCHEMA-002): the business-fact idempotency anchor is
 * `source_key` — the derived nullable key '{kind}:{source}' where source
 * is the first non-null of order_id / refund_ref / payout_ref (NULL for
 * manual 'adjustment' rows). The repository writes it on append; the
 * UNIQUE index is the race backstop behind the application-level
 * findByOrderAndKind / findByRefAndKind guards.
 *
 * @covers FIN-001 FIN-002
 */
final class LedgerTransaction
{
    /**
     * @param array<string, mixed>|null $commissionConfigSnapshot decoded JSON
     *        snapshot {rule_id?, rate_bps, version?, default?}
     */
    public function __construct(
        public readonly int $id,
        public readonly string $txnRef,
        public readonly string $kind,
        public readonly ?int $orderId,
        public readonly ?string $refundRef,
        public readonly ?string $payoutRef,
        public readonly string $currency,
        public readonly ?array $commissionConfigSnapshot,
        public readonly ?DateTimeImmutable $createdAt,
    ) {
    }

    /**
     * Derived persistence anchor (ADR-0028): '{kind}:{source}'. The
     * business-fact source per kind: refund adjustments are identified by
     * their refund_ref (P1-RF-01: one append row per refund OPERATION —
     * many partial refunds of one order must not collide), settlements by
     * their order_id, payouts by their payout_ref; NULL for manual
     * 'adjustment' rows (multiple allowed by design — the audit trail
     * lives in audit_logs).
     */
    public function sourceKey(): ?string
    {
        return self::deriveSourceKey($this->kind, $this->orderId, $this->refundRef, $this->payoutRef);
    }

    /**
     * Shared derivation (also used by the repository writer and tests):
     * the physical anchor behind the nullable UNIQUE index.
     *
     * P1-RF-01 correction: refund adjustments carry BOTH order_id and
     * refund_ref — the business fact is the refund OPERATION, so refund_ref
     * takes precedence for that kind (the pre-P1 order-id-first derivation
     * physically forbade a second partial refund of the same order).
     */
    public static function deriveSourceKey(string $kind, ?int $orderId, ?string $refundRef, ?string $payoutRef): ?string
    {
        $source = match ($kind) {
            LedgerTransactionKind::REFUND_ADJUSTMENT => $refundRef ?? ($orderId !== null ? (string) $orderId : $payoutRef),
            default => $orderId !== null ? (string) $orderId : $refundRef ?? $payoutRef,
        };

        return $source === null ? null : sprintf('%s:%s', $kind, $source);
    }

    /**
     * New, not-yet-persisted transaction (id 0) — repositories assign the id.
     */
    public static function new(
        string $txnRef,
        string $kind,
        string $currency,
        ?int $orderId = null,
        ?string $refundRef = null,
        ?string $payoutRef = null,
        ?array $commissionConfigSnapshot = null,
        ?DateTimeImmutable $createdAt = null,
    ): self {
        LedgerTransactionKind::assertValid($kind);

        return new self(0, $txnRef, $kind, $orderId, $refundRef, $payoutRef, $currency, $commissionConfigSnapshot, $createdAt);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $snapshot = null;

        if (isset($row['commission_config_snapshot']) && is_string($row['commission_config_snapshot']) && $row['commission_config_snapshot'] !== '') {
            $decoded = json_decode($row['commission_config_snapshot'], true);
            $snapshot = is_array($decoded) ? $decoded : null;
        }

        return new self(
            (int) ($row['id'] ?? 0),
            (string) ($row['txn_ref'] ?? ''),
            (string) ($row['kind'] ?? ''),
            isset($row['order_id']) && $row['order_id'] !== null ? (int) $row['order_id'] : null,
            isset($row['refund_ref']) && $row['refund_ref'] !== null ? (string) $row['refund_ref'] : null,
            isset($row['payout_ref']) && $row['payout_ref'] !== null ? (string) $row['payout_ref'] : null,
            (string) ($row['currency'] ?? ''),
            $snapshot,
            isset($row['created_at']) && $row['created_at'] !== null
                ? new DateTimeImmutable((string) $row['created_at']) : null,
        );
    }

    /** @return array<string, mixed> ViewModel-safe payload */
    public function toArray(): array
    {
        return [
            'id'                => $this->id,
            'txn_ref'           => $this->txnRef,
            'kind'              => $this->kind,
            'order_id'          => $this->orderId,
            'refund_ref'        => $this->refundRef,
            'payout_ref'        => $this->payoutRef,
            'currency'          => $this->currency,
            'commission_config' => $this->commissionConfigSnapshot,
            'created_at'        => $this->createdAt?->format('Y-m-d H:i:s'),
        ];
    }
}
