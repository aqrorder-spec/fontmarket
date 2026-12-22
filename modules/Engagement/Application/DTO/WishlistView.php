<?php

declare(strict_types=1);

namespace Modules\Engagement\Application\DTO;

/**
 * Wishlist view row (ENG read side): the wishlist row plus per-item
 * product cards resolved LIVE through the Catalog seam (ADR-0026 §7 —
 * the wishlist never stores product truth; an unpublished/unknown
 * product renders as unavailable, never as purchasable).
 *
 * @covers ENG-004 ENG-005
 */
final class WishlistView
{
    /**
     * @param list<array<string, mixed>> $itemCards resolved card arrays
     */
    private function __construct(
        public readonly int $id,
        public readonly int $ownerId,
        public readonly string $name,
        public readonly string $visibility,
        public readonly array $itemCards,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
    ) {
    }

    /**
     * @param array<string, mixed>       $row       wishlist row
     * @param list<array<string, mixed>> $itemCards resolved cards
     */
    public static function fromRow(array $row, array $itemCards): self
    {
        return new self(
            id: (int) ($row['id'] ?? 0),
            ownerId: (int) ($row['owner_id'] ?? 0),
            name: (string) ($row['name'] ?? ''),
            visibility: (string) ($row['visibility'] ?? 'private'),
            itemCards: $itemCards,
            createdAt: $row['created_at'] ?? null,
            updatedAt: $row['updated_at'] ?? null,
        );
    }

    /** @return array<string, mixed> ViewModel-safe payload */
    public function toArray(): array
    {
        return [
            'id'         => $this->id,
            'owner_id'   => $this->ownerId,
            'name'       => $this->name,
            'visibility' => $this->visibility,
            'items'      => $this->itemCards,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ];
    }
}
