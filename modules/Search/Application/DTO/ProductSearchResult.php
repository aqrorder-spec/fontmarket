<?php

declare(strict_types=1);

namespace Modules\Search\Application\DTO;

/**
 * Readonly search-result row (SRC-001) carried across SearchQueryInterface
 * and into storefront ViewModels. Row shape mirrors the explicit projection
 * in PublishedProductProjection (raw repository rows rehydrate cleanly;
 * SQLite/MySQLi values are coerced alike).
 *
 * Money stays integer minor units + currency code (CONVENTIONS; no floats);
 * the display string is derived by integer division only.
 *
 * @covers SRC-001
 */
final class ProductSearchResult
{
    public function __construct(
        public readonly int $id,
        public readonly int $creatorId,
        public readonly string $slug,
        public readonly string $displayName,
        public readonly string $familyName,
        public readonly string $foundry,
        public readonly string $shortDescription,
        public readonly ?string $classification,
        public readonly int $amountMinor,
        public readonly string $currency,
        public readonly ?string $publishedAt,
    ) {
    }

    /**
     * @param array<string, mixed> $row raw projection row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) ($row['id'] ?? 0),
            (int) ($row['creator_id'] ?? 0),
            (string) ($row['slug'] ?? ''),
            (string) ($row['display_name'] ?? ''),
            (string) ($row['family_name'] ?? ''),
            (string) ($row['foundry'] ?? ''),
            (string) ($row['short_description'] ?? ''),
            isset($row['classification']) && $row['classification'] !== null
                ? (string) $row['classification']
                : null,
            (int) ($row['price_amount_minor'] ?? 0),
            (string) ($row['currency'] ?? ''),
            isset($row['published_at']) && $row['published_at'] !== null
                ? (string) $row['published_at']
                : null,
        );
    }

    /**
     * ViewModel-friendly payload: identity + taxonomy + money + a safe
     * description excerpt (presentation shaping only; no business rules).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'                => $this->id,
            'creator_id'        => $this->creatorId,
            'slug'              => $this->slug,
            'display_name'      => $this->displayName,
            'family_name'       => $this->familyName,
            'foundry'           => $this->foundry,
            'short_description' => $this->excerpt($this->shortDescription),
            'classification'    => $this->classification,
            'amount_minor'      => $this->amountMinor,
            'currency'          => $this->currency,
            'price_display'     => sprintf('%d.%02d', intdiv($this->amountMinor, 100), $this->amountMinor % 100),
            'published_at'      => $this->publishedAt,
        ];
    }

    /** Word-boundary excerpt for grid cards (read-side shaping only). */
    private function excerpt(string $text, int $max = 140): string
    {
        $text = trim($text);

        if (mb_strlen($text) <= $max) {
            return $text;
        }

        $cut    = mb_substr($text, 0, $max);
        $offset = (int) mb_strrpos($cut . ' ', ' ');

        return ($offset > 80 ? mb_substr($cut, 0, $offset) : $cut) . '…';
    }
}
