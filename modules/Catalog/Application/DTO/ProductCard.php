<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\DTO;

/**
 * Readonly card for the public catalog listing (published products only —
 * CAT-007). Carried out of the query service and rendered as a ViewModel
 * array by the controller.
 *
 * @covers CAT-007
 */
final class ProductCard
{
    public function __construct(
        public readonly int $id,
        public readonly string $slug,
        public readonly string $displayName,
        public readonly string $familyName,
        public readonly ?string $foundry,
        public readonly int $creatorId,
        public readonly ?int $priceMinor,
        public readonly ?string $currency,
        public readonly ?string $publishedAt,
    ) {
    }

    /**
     * Row shape: joined products + font_families projection (raw SQLite or
     * MySQLi rows alike; values coerced).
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
            isset($row['foundry']) && $row['foundry'] !== null ? (string) $row['foundry'] : null,
            (int) ($row['creator_id'] ?? 0),
            isset($row['price_amount_minor']) && $row['price_amount_minor'] !== null ? (int) $row['price_amount_minor'] : null,
            isset($row['currency']) && $row['currency'] !== null ? (string) $row['currency'] : null,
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
            'foundry'           => $this->foundry,
            'creator_id'       => $this->creatorId,
            'price_amount_minor' => $this->priceMinor,
            'currency'          => $this->currency,
            'published_at'      => $this->publishedAt,
        ];
    }
}
