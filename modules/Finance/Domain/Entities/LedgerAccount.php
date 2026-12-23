<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Entities;

use DateTimeImmutable;

/**
 * Ledger account: one row per (owner_type, creator_id, currency). Creator
 * accounts are lazily created by RecordOrderSettlement; the platform
 * account is a singleton per currency seeded lazily on first settlement.
 *
 * ADR-0028 (audit FIN-SCHEMA-001): the physical singleton/uniqueness
 * guarantee is `account_key` — the derived non-null key
 * 'platform:{currency}' / 'creator:{id}:{currency}' with a UNIQUE
 * index (MySQL UNIQUE ignores NULL creator_id rows, so the old
 * (owner_type, creator_id, currency) index could not back the platform
 * singleton). The repository writes the key on every insert; the
 * domain-side guard remains the fast path, the index is the race
 * backstop.
 *
 * @covers FIN-002
 */
final class LedgerAccount
{
    public const OWNER_CREATOR  = 'creator';
    public const OWNER_PLATFORM = 'platform';

    public function __construct(
        public readonly int $id,
        public readonly string $ownerType,
        public readonly ?int $creatorId,
        public readonly string $currency,
        public readonly ?DateTimeImmutable $createdAt,
        public readonly ?DateTimeImmutable $updatedAt,
    ) {
    }

    /**
     * Derived persistence anchor (ADR-0028): 'platform:{currency}' for
     * the platform singleton rows, 'creator:{id}:{currency}' otherwise.
     * The migration backfill and the repository insert share this exact
     * format (integration tests pin the equivalence).
     */
    public function accountKey(): string
    {
        return self::deriveAccountKey($this->ownerType, $this->creatorId, $this->currency);
    }

    /**
     * Shared derivation (also used by the repository writer and tests):
     * the non-null physical anchor behind the UNIQUE index.
     */
    public static function deriveAccountKey(string $ownerType, ?int $creatorId, string $currency): string
    {
        return $creatorId === null
            ? sprintf('platform:%s', $currency)
            : sprintf('creator:%d:%s', $creatorId, $currency);
    }

    public function isCreator(): bool
    {
        return $this->ownerType === self::OWNER_CREATOR;
    }

    public function isPlatform(): bool
    {
        return $this->ownerType === self::OWNER_PLATFORM;
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) ($row['id'] ?? 0),
            (string) ($row['owner_type'] ?? ''),
            isset($row['creator_id']) && $row['creator_id'] !== null ? (int) $row['creator_id'] : null,
            (string) ($row['currency'] ?? ''),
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
            'id'         => $this->id,
            'owner_type' => $this->ownerType,
            'creator_id' => $this->creatorId,
            'currency'   => $this->currency,
            'created_at' => $this->createdAt?->format('Y-m-d H:i:s'),
        ];
    }
}
