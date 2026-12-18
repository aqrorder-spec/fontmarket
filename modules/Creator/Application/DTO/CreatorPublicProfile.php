<?php

declare(strict_types=1);

namespace Modules\Creator\Application\DTO;

/**
 * Public creator profile DTO for cross-module reads (PRD §8.3 query
 * contract; REA-MAP module inventory: "CreatorPublicProfile query").
 *
 * Carries ONLY storefront-safe fields — no moderation state, no payout
 * data, no email (PRD §27.6: Admin and Storefront use separate data).
 *
 * @covers CRT-002
 */
final readonly class CreatorPublicProfile
{
    public function __construct(
        public readonly int $userId,
        public readonly string $slug,
        public readonly string $displayName,
        public readonly ?string $tagline,
        public readonly ?string $bio,
    ) {
    }

    /**
     * @param array<string, mixed> $row projection row from the store repository
     *                                   (user_id, slug, display_name, tagline, bio)
     */
    public static function fromRow(array $row): self
    {
        return new self(
            userId: (int) $row['user_id'],
            slug: (string) $row['slug'],
            displayName: (string) $row['display_name'],
            tagline: $row['tagline'] ?? null,
            bio: $row['bio'] ?? null,
        );
    }

    /**
     * @return array<string, mixed> ViewModel-ready array.
     */
    public function toArray(): array
    {
        return [
            'user_id'      => $this->userId,
            'slug'         => $this->slug,
            'display_name' => $this->displayName,
            'tagline'      => $this->tagline,
            'bio'          => $this->bio,
        ];
    }
}
