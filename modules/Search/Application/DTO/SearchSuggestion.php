<?php

declare(strict_types=1);

namespace Modules\Search\Application\DTO;

/**
 * Search-box suggestion row (typeahead completion, published products only).
 *
 * @covers SRC-001 (optional /search/suggest surface)
 */
final class SearchSuggestion
{
    public function __construct(
        public readonly string $text,
        public readonly string $slug,
    ) {
    }

    /**
     * @param array<string, mixed> $row raw projection row (display_name, slug)
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (string) ($row['display_name'] ?? ''),
            (string) ($row['slug'] ?? ''),
        );
    }

    /**
     * @return array{type: string, text: string, slug: string}
     */
    public function toArray(): array
    {
        return [
            'type' => 'product',
            'text' => $this->text,
            'slug' => $this->slug,
        ];
    }
}
