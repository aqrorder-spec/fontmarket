<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\DTO;

/**
 * Readonly row of the creator's own product listing (CAT-001: every status
 * visible to the owning creator; drafts never public).
 *
 * @covers CAT-001
 */
final class CreatorProductRow
{
    public function __construct(
        public readonly int $id,
        public readonly string $slug,
        public readonly string $displayName,
        public readonly string $familyName,
        public readonly string $status,
        public readonly int $version,
        public readonly ?int $priceMinor,
        public readonly ?string $currency,
        public readonly ?string $updatedAt,
        public readonly ?string $publishedAt,
    ) {
    }

    /**
     * Row shape: creator-scoped products + font_families projection.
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
            (string) ($row['status'] ?? ''),
            (int) ($row['version'] ?? 1),
            isset($row['price_amount_minor']) && $row['price_amount_minor'] !== null ? (int) $row['price_amount_minor'] : null,
            isset($row['currency']) && $row['currency'] !== null ? (string) $row['currency'] : null,
            isset($row['updated_at']) && $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
            isset($row['published_at']) && $row['published_at'] !== null ? (string) $row['published_at'] : null,
        );
    }

    /**
     * @return array<string, mixed> ViewModel-safe payload
     */
    public function toArray(): array
    {
        return [
            'id'                => $this->id,
            'slug'              => $this->slug,
            'display_name'     => $this->displayName,
            'family_name'      => $this->familyName,
            'status'            => $this->status,
            'version'           => $this->version,
            'price_amount_minor' => $this->priceMinor,
            'currency'          => $this->currency,
            'updated_at'        => $this->updatedAt,
            'published_at'      => $this->publishedAt,
        ];
    }
}
