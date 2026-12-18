<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Entities;

use DateTimeImmutable;
use Modules\Finance\Domain\Enums\LedgerEntryCategory;

/**
 * Ledger entry: one append-only double-entry line. Money is integer minor
 * units + currency (ADR-0010); direction is 'credit'|'debit'; the category
 * fixes the meaning (see LedgerEntryCategory). NO updates, NO deletes
 * (invariant 9) — corrections are reversal entries in a new transaction.
 *
 * @covers FIN-002
 */
final class LedgerEntry
{
    public const DIRECTION_DEBIT  = 'debit';
    public const DIRECTION_CREDIT = 'credit';

    public function __construct(
        public readonly int $id,
        public readonly int $ledgerTransactionId,
        public readonly int $ledgerAccountId,
        public readonly string $direction,
        public readonly string $category,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly ?DateTimeImmutable $createdAt,
    ) {
    }

    /**
     * New, not-yet-persisted entry (ledgerTransactionId filled by the
     * repository when the owning transaction is appended).
     */
    public static function new(
        int $ledgerAccountId,
        string $direction,
        string $category,
        int $amountMinor,
        string $currency,
        ?DateTimeImmutable $createdAt = null,
    ): self {
        if (! in_array($direction, [self::DIRECTION_DEBIT, self::DIRECTION_CREDIT], true)) {
            throw new \InvalidArgumentException(sprintf('Invalid ledger entry direction "%s".', $direction));
        }

        if (! in_array($category, LedgerEntryCategory::ALL, true)) {
            throw new \InvalidArgumentException(sprintf('Invalid ledger entry category "%s".', $category));
        }

        if ($amountMinor < 0) {
            throw new \InvalidArgumentException('Ledger entry amount must be non-negative minor units.');
        }

        return new self(0, 0, $ledgerAccountId, $direction, $category, $amountMinor, $currency, $createdAt);
    }

    /** Clone with the owning transaction id (repository-side assignment). */
    public function withTransactionId(int $ledgerTransactionId): self
    {
        return new self(
            $this->id,
            $ledgerTransactionId,
            $this->ledgerAccountId,
            $this->direction,
            $this->category,
            $this->amountMinor,
            $this->currency,
            $this->createdAt,
        );
    }

    public function isCredit(): bool
    {
        return $this->direction === self::DIRECTION_CREDIT;
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) ($row['id'] ?? 0),
            (int) ($row['ledger_transaction_id'] ?? 0),
            (int) ($row['ledger_account_id'] ?? 0),
            (string) ($row['direction'] ?? ''),
            (string) ($row['category'] ?? ''),
            (int) ($row['amount_minor'] ?? 0),
            (string) ($row['currency'] ?? ''),
            isset($row['created_at']) && $row['created_at'] !== null
                ? new DateTimeImmutable((string) $row['created_at']) : null,
        );
    }

    /** @return array<string, mixed> ViewModel-safe payload */
    public function toArray(): array
    {
        return [
            'id'                      => $this->id,
            'ledger_transaction_id'   => $this->ledgerTransactionId,
            'ledger_account_id'       => $this->ledgerAccountId,
            'direction'               => $this->direction,
            'category'                => $this->category,
            'amount_minor'            => $this->amountMinor,
            'currency'                => $this->currency,
            'created_at'              => $this->createdAt?->format('Y-m-d H:i:s'),
        ];
    }
}
