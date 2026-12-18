<?php

declare(strict_types=1);

namespace Modules\Cart\Domain\Entities;

use InvalidArgumentException;

/**
 * Cart aggregate root (CHK-001..003; PRD §6.5): ONE cart per user, holding
 * only the user id and the currency resolved from the first item
 * (single-currency cart; mixed-currency policy TBD, DEC-008).
 *
 * Deliberately price-free (CHK-002): no unit prices, no totals — the cart
 * stores identifiers and quantities only; money is resolved server-side at
 * read/checkout time through the Catalog pricing seam.
 *
 * Pure PHP (no CI4 dependencies) per ARCHITECTURE.md Domain layering —
 * mirrors the Catalog entity style (fromRow/toArray).
 *
 * @covers CHK-001 CHK-002 CHK-003
 */
final class Cart
{
    private function __construct(
        public readonly ?int $id,
        public readonly int $userId,
        public readonly ?string $currency,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
    ) {
        if ($currency !== null && preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid ISO-4217 currency "%s".', $currency));
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            userId: (int) ($row['user_id'] ?? 0),
            currency: isset($row['currency']) && $row['currency'] !== null ? (string) $row['currency'] : null,
            createdAt: isset($row['created_at']) && $row['created_at'] !== null ? (string) $row['created_at'] : null,
            updatedAt: isset($row['updated_at']) && $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
        );
    }

    /**
     * CI4 4.7 DataConverter rehydration target (ProductsModel pattern).
     *
     * @param array<string, mixed> $row
     */
    public static function reconstruct(array $row): self
    {
        return self::fromRow($row);
    }

    /**
     * New cart row (created lazily on the first add-to-cart; the currency
     * is resolved from that first item).
     */
    public static function draft(int $userId, ?string $currency = null): self
    {
        return new self(null, $userId, $currency, null, null);
    }

    /**
     * @return array<string, string|int|null> persistence row (id omitted: AI)
     */
    public function toRow(): array
    {
        return [
            'user_id'   => $this->userId,
            'currency'  => $this->currency,
        ];
    }

    /**
     * @return array<string, mixed> ViewModel-safe payload
     */
    public function toArray(): array
    {
        return [
            'id'         => $this->id,
            'user_id'    => $this->userId,
            'currency'   => $this->currency,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}
