<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Entities;

use InvalidArgumentException;

/**
 * Font family identity record (PRD §6.3 attributes: family name, foundry).
 *
 * 1:1 with a product (products.font_family_id UNIQUE): the product is the
 * sellable wrapper of the family; styles and glyph/language metadata hang
 * off the family (CAT-002/CAT-004).
 *
 * Pure PHP (no CI4 dependencies) per ARCHITECTURE.md Domain layering.
 *
 * @covers CAT-001 CAT-002 CAT-004
 */
final class FontFamily
{
    public const FAMILY_NAME_MAX_LENGTH = 191;
    public const FOUNDRY_MAX_LENGTH = 191;

    private function __construct(
        public readonly ?int $id,
        public readonly string $familyName,
        public readonly ?string $foundry,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
    ) {
        if ($familyName === '' || strlen($familyName) > self::FAMILY_NAME_MAX_LENGTH) {
            throw new InvalidArgumentException(
                'Family name must be 1..' . self::FAMILY_NAME_MAX_LENGTH . ' characters.',
            );
        }

        if ($foundry !== null && strlen($foundry) > self::FOUNDRY_MAX_LENGTH) {
            throw new InvalidArgumentException(
                'Foundry must be at most ' . self::FOUNDRY_MAX_LENGTH . ' characters.',
            );
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            familyName: (string) ($row['family_name'] ?? ''),
            foundry: isset($row['foundry']) && $row['foundry'] !== null ? (string) $row['foundry'] : null,
            createdAt: isset($row['created_at']) && $row['created_at'] !== null ? (string) $row['created_at'] : null,
            updatedAt: isset($row['updated_at']) && $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function reconstruct(array $row): self
    {
        return self::fromRow($row);
    }

    /**
     * New family state before first persistence (created with its product
     * in the same use case transaction — CAT-001).
     */
    public static function draft(string $familyName, ?string $foundry = null): self
    {
        return new self(null, $familyName, $foundry, null, null);
    }

    /** Immutable copy carrying editable fields (updated via the product aggregate). */
    public function withDetails(string $familyName, ?string $foundry): self
    {
        return new self($this->id, $familyName, $foundry, $this->createdAt, $this->updatedAt);
    }

    /**
     * @return array<string, string|int|null>
     */
    public function toRow(): array
    {
        return [
            'family_name' => $this->familyName,
            'foundry'     => $this->foundry,
        ];
    }

    /**
     * @return array<string, mixed> ViewModel-safe payload
     */
    public function toArray(): array
    {
        return [
            'id'          => $this->id,
            'family_name' => $this->familyName,
            'foundry'     => $this->foundry,
            'created_at'  => $this->createdAt,
            'updated_at'  => $this->updatedAt,
        ];
    }
}
