<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Entities;

use DateTimeImmutable;
use Modules\Finance\Domain\Enums\ReconciliationItemStatus;

/**
 * Payout reconciliation item (FIN-006): book-vs-provider comparison row for
 * one payout transaction. Created 'pending' by ReconcilePayouts, then moved
 * to 'matched'/'mismatched' when the (fake, DEC-006) provider observation
 * arrives — the PAY-006-analogue pattern for payouts.
 *
 * @covers FIN-006
 */
final class PayoutReconciliationItem
{
    public const SOURCE_PROVIDER = 'provider';
    public const SOURCE_BANK      = 'bank';

    public function __construct(
        public readonly int $id,
        public readonly int $payoutTransactionId,
        public readonly int $expectedMinor,
        public readonly ?int $observedMinor,
        public readonly string $currency,
        public readonly string $source,
        public readonly ?string $observedRef,
        public readonly string $status,
        public readonly ?DateTimeImmutable $createdAt,
    ) {
    }

    /**
     * New, not-yet-persisted item in 'pending' state.
     */
    public static function new(
        int $payoutTransactionId,
        int $expectedMinor,
        string $currency,
        string $source = self::SOURCE_PROVIDER,
        ?DateTimeImmutable $createdAt = null,
    ): self {
        return new self(
            0,
            $payoutTransactionId,
            $expectedMinor,
            null,
            $currency,
            $source,
            null,
            ReconciliationItemStatus::Pending->value,
            $createdAt,
        );
    }

    /** Clone with the observation and its derived status (guarded upstream). */
    public function withObservation(?int $observedMinor, ?string $observedRef, ?DateTimeImmutable $at = null): self
    {
        $status = $observedMinor === null
            ? ReconciliationItemStatus::Pending->value
            : ($observedMinor === $this->expectedMinor
                ? ReconciliationItemStatus::Matched->value
                : ReconciliationItemStatus::Mismatched->value);

        return new self(
            $this->id,
            $this->payoutTransactionId,
            $this->expectedMinor,
            $observedMinor,
            $this->currency,
            $this->source,
            $observedRef,
            $status,
            $at ?? $this->createdAt,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) ($row['id'] ?? 0),
            (int) ($row['payout_transaction_id'] ?? 0),
            (int) ($row['expected_minor'] ?? 0),
            isset($row['observed_minor']) && $row['observed_minor'] !== null ? (int) $row['observed_minor'] : null,
            (string) ($row['currency'] ?? ''),
            (string) ($row['source'] ?? self::SOURCE_PROVIDER),
            isset($row['observed_ref']) && $row['observed_ref'] !== null ? (string) $row['observed_ref'] : null,
            (string) ($row['status'] ?? ReconciliationItemStatus::Pending->value),
            isset($row['created_at']) && $row['created_at'] !== null
                ? new DateTimeImmutable((string) $row['created_at']) : null,
        );
    }

    /** @return array<string, mixed> ViewModel-safe payload */
    public function toArray(): array
    {
        return [
            'id'                     => $this->id,
            'payout_transaction_id'  => $this->payoutTransactionId,
            'expected_minor'         => $this->expectedMinor,
            'observed_minor'         => $this->observedMinor,
            'currency'               => $this->currency,
            'source'                 => $this->source,
            'observed_ref'           => $this->observedRef,
            'status'                 => $this->status,
        ];
    }
}
