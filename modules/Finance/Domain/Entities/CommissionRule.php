<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Entities;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Commission rule: mutable configuration (NOT a ledger row — updates are
 * allowed; history is preserved by the per-transaction snapshot in
 * ledger_transactions.commission_config_snapshot). Ships EMPTY per DEC-010.
 *
 * @covers FIN-001
 */
final class CommissionRule
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly int $rateBps,
        public readonly ?string $currency,
        public readonly bool $isActive,
        public readonly int $version,
        public readonly ?DateTimeImmutable $createdAt,
        public readonly ?DateTimeImmutable $updatedAt,
    ) {
    }

    /**
     * New, not-yet-persisted rule (id 0) — repositories assign the id.
     */
    public static function new(
        string $name,
        int $rateBps,
        ?string $currency,
        bool $isActive = true,
        int $version = 1,
    ): self {
        if ($rateBps < 0 || $rateBps > 10000) {
            throw new InvalidArgumentException('Commission rate must be within 0..10000 basis points.');
        }

        if ($currency !== null && preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid currency "%s".', $currency));
        }

        if ($name === '') {
            throw new InvalidArgumentException('Commission rule name must not be empty.');
        }

        return new self(0, $name, $rateBps, $currency, $isActive, $version, null, null);
    }

    /** Clone with a new config version (updates bump the version). */
    public function withConfig(string $name, int $rateBps, ?string $currency, bool $isActive): self
    {
        return self::new($name, $rateBps, $currency, $isActive, $this->version + 1)
            ->withId($this->id);
    }

    public function withId(int $id): self
    {
        return new self($id, $this->name, $this->rateBps, $this->currency, $this->isActive, $this->version, $this->createdAt, $this->updatedAt);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) ($row['id'] ?? 0),
            (string) ($row['name'] ?? ''),
            (int) ($row['rate_basis_points'] ?? 0),
            isset($row['currency']) && $row['currency'] !== null ? (string) $row['currency'] : null,
            (bool) ($row['is_active'] ?? false),
            (int) ($row['version'] ?? 1),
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
            'name'              => $this->name,
            'rate_basis_points' => $this->rateBps,
            'currency'          => $this->currency,
            'is_active'         => $this->isActive,
            'version'           => $this->version,
        ];
    }
}
