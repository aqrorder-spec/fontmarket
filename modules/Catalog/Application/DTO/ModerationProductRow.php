<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\DTO;

/**
 * Readonly row for the moderation queue listing (CAT-007: submitted /
 * under_review / suspended products awaiting moderator action).
 *
 * @covers CAT-007
 */
final class ModerationProductRow
{
    public function __construct(
        public readonly int $id,
        public readonly string $slug,
        public readonly string $displayName,
        public readonly string $familyName,
        public readonly int $creatorId,
        public readonly string $status,
        public readonly int $version,
        public readonly ?string $updatedAt,
    ) {
    }

    /**
     * Row shape: joined products + font_families projection from the
     * moderation queue query.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) ($row['id'] ?? 0),
            (string) ($row['slug'] ?? ''),
            (string) ($row['display_name'] ?? ''),
            (string) ($row['family_name'] ?? ''),
            (int) ($row['creator_id'] ?? 0),
            (string) ($row['status'] ?? ''),
            (int) ($row['version'] ?? 1),
            isset($row['updated_at']) && $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
        );
    }

    /**
     * @return array<string, mixed> ViewModel-safe payload
     */
    public function toArray(): array
    {
        return [
            'id'            => $this->id,
            'slug'          => $this->slug,
            'display_name'  => $this->displayName,
            'family_name'   => $this->familyName,
            'creator_id'    => $this->creatorId,
            'status'        => $this->status,
            'version'       => $this->version,
            'updated_at'    => $this->updatedAt,
        ];
    }
}
