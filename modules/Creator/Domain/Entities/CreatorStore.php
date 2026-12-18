<?php

declare(strict_types=1);

namespace Modules\Creator\Domain\Entities;

use InvalidArgumentException;

/**
 * Creator store profile entity (CRT-002).
 *
 * Public visibility of the store is NOT a column here: it follows the
 * application decision (PRD CRT-002 acceptance: "status publik mengikuti
 * approval/policy") and is resolved by the public read query which joins
 * approved applications.
 *
 * @covers CRT-002
 */
final class CreatorStore
{
    /** ASCII lowercase slug grammar: lowercase letters/digits joined by single dashes. */
    public const SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    public const SLUG_MAX_LENGTH = 120;

    public function __construct(
        public readonly ?int $id,
        public readonly int $userId,
        public readonly string $slug,
        public readonly string $displayName,
        public readonly ?string $tagline,
        public readonly ?string $bio,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
    ) {
        self::assertValidSlug($slug);
    }

    /**
     * Named constructor from a repository row (CONVENTIONS: ::fromRow).
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            userId: (int) $row['user_id'],
            slug: (string) $row['slug'],
            displayName: (string) $row['display_name'],
            tagline: $row['tagline'] ?? null,
            bio: $row['bio'] ?? null,
            createdAt: $row['created_at'] ?? null,
            updatedAt: $row['updated_at'] ?? null,
        );
    }

    /**
     * Static hydration seam for CI4 DataConverter (model $returnType binding).
     *
     * @param array<string, mixed> $row
     */
    public static function reconstruct(array $row): self
    {
        return self::fromRow($row);
    }

    /**
     * Slug grammar guard (CRT-002: unique slug, ASCII lowercase/dashes).
     * Uniqueness is enforced by the DB unique index + use-case check;
     * this guard only validates the character grammar and length.
     */
    public static function assertValidSlug(string $slug): void
    {
        if ($slug === '' || strlen($slug) > self::SLUG_MAX_LENGTH) {
            throw new InvalidArgumentException(
                sprintf('Store slug must be 1-%d characters long.', self::SLUG_MAX_LENGTH)
            );
        }

        if (preg_match(self::SLUG_PATTERN, $slug) !== 1) {
            throw new InvalidArgumentException(
                'Store slug may only contain ASCII lowercase letters, digits, and single dashes.'
            );
        }
    }

    /**
     * Immutable update with ownership anchor preserved (CRT-004: user_id never
     * changes through the update use case; a store is owned by exactly one user).
     */
    public function withProfile(string $slug, string $displayName, ?string $tagline, ?string $bio): self
    {
        return new self(
            id: $this->id,
            userId: $this->userId,
            slug: $slug,
            displayName: $displayName,
            tagline: $tagline,
            bio: $bio,
            createdAt: $this->createdAt,
            updatedAt: $this->updatedAt,
        );
    }

    /**
     * @return array<string, mixed> ViewModel-safe array (owner-facing fields only).
     */
    public function toArray(): array
    {
        return [
            'id'           => $this->id,
            'user_id'      => $this->userId,
            'slug'         => $this->slug,
            'display_name' => $this->displayName,
            'tagline'      => $this->tagline,
            'bio'          => $this->bio,
            'created_at'   => $this->createdAt,
            'updated_at'   => $this->updatedAt,
        ];
    }
}
