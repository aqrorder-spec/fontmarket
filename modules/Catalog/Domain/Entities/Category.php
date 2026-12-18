<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Entities;

use InvalidArgumentException;

/**
 * Category taxonomy value (CAT-003). Admin-managed lookup table; only
 * active values are offered by filters and accepted on product assignment.
 *
 * Pure PHP (no CI4 dependencies) per ARCHITECTURE.md Domain layering.
 *
 * @covers CAT-003
 */
final class Category
{
    public const NAME_MAX_LENGTH = 191;
    public const SLUG_MAX_LENGTH = 191;

    private function __construct(
        public readonly ?int $id,
        public readonly string $slug,
        public readonly string $name,
        public readonly bool $isActive,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
    ) {
        if ($name === '' || strlen($name) > self::NAME_MAX_LENGTH) {
            throw new InvalidArgumentException('Category name must be 1..' . self::NAME_MAX_LENGTH . ' characters.');
        }

        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) !== 1 || strlen($slug) > self::SLUG_MAX_LENGTH) {
            throw new InvalidArgumentException(sprintf('Category slug "%s" is not url-safe.', $slug));
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            slug: (string) ($row['slug'] ?? ''),
            name: (string) ($row['name'] ?? ''),
            isActive: (bool) ($row['is_active'] ?? true),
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

    public static function draft(string $name, string $slug, bool $isActive = true): self
    {
        return new self(null, $slug, $name, $isActive, null, null);
    }

    public function withDetails(string $name, bool $isActive): self
    {
        return new self($this->id, $this->slug, $name, $isActive, $this->createdAt, $this->updatedAt);
    }

    /**
     * @return array<string, string|int|bool|null>
     */
    public function toRow(): array
    {
        return [
            'slug'      => $this->slug,
            'name'     => $this->name,
            'is_active' => $this->isActive,
        ];
    }

    /**
     * @return array<string, mixed> ViewModel-safe payload
     */
    public function toArray(): array
    {
        return [
            'id'        => $this->id,
            'slug'      => $this->slug,
            'name'      => $this->name,
            'is_active' => $this->isActive,
        ];
    }
}
