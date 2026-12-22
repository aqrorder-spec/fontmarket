<?php

declare(strict_types=1);

namespace Modules\Engagement\Domain\Entities;

use InvalidArgumentException;
use Modules\Engagement\Config\EngagementRules;
use Modules\Engagement\Domain\Enums\WishlistVisibility;
use Modules\Engagement\Domain\Policies\WishlistVisibilityPolicy;

/**
 * Wishlist aggregate root (PRD §6.11 ENG; `wishlists` row; ADR-0026 §7).
 *
 * The wishlist carries NO product truth (no price/name copies): items
 * reference product ids and every card resolves live through the Catalog
 * seam. Default visibility is PRIVATE; the owner may flip it PUBLIC —
 * read access is decided by WishlistVisibilityPolicy, mutations stay
 * owner-only regardless of visibility.
 *
 * Immutable-by-construction with with* transitions (house convention).
 *
 * @covers ENG-004
 */
final class Wishlist
{
    private function __construct(
        public readonly ?int $id,
        public readonly int $ownerId,
        public readonly string $name,
        public readonly WishlistVisibility $visibility,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
    ) {
        if ($ownerId < 1) {
            throw new InvalidArgumentException('Wishlist owner id must be positive.');
        }

        $trimmed = trim($name);

        if ($trimmed === '' || mb_strlen($trimmed) > EngagementRules::WISHLIST_NAME_MAX_LENGTH) {
            throw new InvalidArgumentException('Wishlist name is missing or exceeds the maximum length.');
        }
    }

    /**
     * Owner creation path — visibility defaults to PRIVATE (ADR-0026 §7;
     * ownerId always comes from the authenticated actor, never a client
     * field).
     */
    public static function create(int $ownerId, string $name): self
    {
        return new self(
            id: null,
            ownerId: $ownerId,
            name: $name,
            visibility: WishlistVisibility::PRIVATE,
            createdAt: null,
            updatedAt: null,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            ownerId: (int) ($row['owner_id'] ?? 0),
            name: (string) ($row['name'] ?? ''),
            visibility: WishlistVisibility::from((string) ($row['visibility'] ?? WishlistVisibility::PRIVATE->value)),
            createdAt: $row['created_at'] ?? null,
            updatedAt: $row['updated_at'] ?? null,
        );
    }

    /**
     * CI4 4.7 DataConverter seam (model $returnType binding).
     *
     * @param array<string, mixed> $row
     */
    public static function reconstruct(array $row): self
    {
        return self::fromRow($row);
    }

    /** Owner rename (content field only; ownership immutable). */
    public function rename(string $name): self
    {
        return new self($this->id, $this->ownerId, $name, $this->visibility, $this->createdAt, $this->updatedAt);
    }

    /** Visibility switch (UpdateWishlistVisibility use case). */
    public function withVisibility(WishlistVisibility $visibility): self
    {
        return new self($this->id, $this->ownerId, $this->name, $visibility, $this->createdAt, $this->updatedAt);
    }

    /**
     * Read gate (delegates to the policy object — the single decision
     * point shared by queries and controllers).
     */
    public function canBeViewedBy(?int $viewerId): bool
    {
        return WishlistVisibilityPolicy::canView($this->visibility, $this->ownerId, $viewerId);
    }

    /** Object-level ownership floor (IDOR, RBAC-REQ-04). */
    public function isOwnedBy(int $userId): bool
    {
        return $this->ownerId === $userId;
    }

    /**
     * Insert row for the persistence layer.
     *
     * @return array<string, mixed>
     */
    public function toInsertRow(): array
    {
        return [
            'owner_id'   => $this->ownerId,
            'name'       => trim($this->name),
            'visibility' => $this->visibility->value,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'         => $this->id,
            'owner_id'   => $this->ownerId,
            'name'       => $this->name,
            'visibility' => $this->visibility->value,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}
