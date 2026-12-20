<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Entities;

use InvalidArgumentException;

/**
 * Platform-curated public collection (CAT-009). Admin-managed showcase
 * group; visibility is the is_visible curation flag — hidden collections
 * never resolve on the public read path.
 *
 * Pure PHP (no CI4 dependencies) per ARCHITECTURE.md Domain layering.
 * Slug rules mirror the taxonomy values (url-safe, max 191).
 *
 * @covers CAT-009
 */
final class Collection
{
    public const TITLE_MAX_LENGTH = 191;
    public const SLUG_MAX_LENGTH = 191;

    private function __construct(
        public readonly ?int $id,
        public readonly string $slug,
        public readonly string $title,
        public readonly ?string $description,
        public readonly bool $isVisible,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
    ) {
        if ($title === '' || strlen($title) > self::TITLE_MAX_LENGTH) {
            throw new InvalidArgumentException('Collection title must be 1..' . self::TITLE_MAX_LENGTH . ' characters.');
        }

        if ($description !== null && strlen($description) > 65535) {
            throw new InvalidArgumentException('Collection description exceeds the TEXT limit.');
        }

        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) !== 1 || strlen($slug) > self::SLUG_MAX_LENGTH) {
            throw new InvalidArgumentException(sprintf('Collection slug "%s" is not url-safe.', $slug));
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
            title: (string) ($row['title'] ?? ''),
            description: isset($row['description']) && $row['description'] !== null ? (string) $row['description'] : null,
            isVisible: (bool) ($row['is_visible'] ?? true),
            createdAt: isset($row['created_at']) && $row['created_at'] !== null ? (string) $row['created_at'] : null,
            updatedAt: isset($row['updated_at']) && $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
        );
    }

    /**
     * New curation draft (CAT-009 write path).
     */
    public static function draft(string $title, string $slug, ?string $description = null, bool $isVisible = true): self
    {
        return new self(null, $slug, $title, $description, $isVisible, null, null);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function reconstruct(array $row): self
    {
        return self::fromRow($row);
    }

    /**
     * Curation edit: title/description/visibility with the identity and
     * the (immutable) slug kept.
     */
    public function with(string $title, ?string $description = null, bool $isVisible = true): self
    {
        return new self(
            $this->id,
            $this->slug,
            $title,
            $description,
            $isVisible,
            $this->createdAt,
            $this->updatedAt,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toRow(): array
    {
        // is_visible stays a raw bool: the model's int-bool cast encodes
        // on write and decodes on read (mirrors Category::toRow()).
        return [
            'slug'        => $this->slug,
            'title'       => $this->title,
            'description' => $this->description,
            'is_visible'  => $this->isVisible,
        ];
    }
}
