<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Entities;

use InvalidArgumentException;

/**
 * One font style/file inside a family (CAT-002: a family product may have
 * many styles, connected to the family, with an adjustable display order).
 *
 * Style descriptors (weight/width/slant/style) are plain validated strings:
 * the PRD lists them as attributes but fixes no scale vocabulary, so no
 * enum is invented here (PRD-silent → free descriptors, documented TBD).
 *
 * Pure PHP (no CI4 dependencies) per ARCHITECTURE.md Domain layering.
 *
 * @covers CAT-002
 */
final class FontStyle
{
    public const NAME_MAX_LENGTH = 191;
    public const DESCRIPTOR_MAX_LENGTH = 32;
    public const STYLE_MAX_LENGTH = 64;

    private function __construct(
        public readonly ?int $id,
        public readonly int $fontFamilyId,
        public readonly string $name,
        public readonly ?string $weight,
        public readonly ?string $width,
        public readonly ?string $slant,
        public readonly ?string $style,
        public readonly int $sortOrder,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
    ) {
        if ($name === '' || strlen($name) > self::NAME_MAX_LENGTH) {
            throw new InvalidArgumentException(
                'Style name must be 1..' . self::NAME_MAX_LENGTH . ' characters.',
            );
        }

        foreach (['weight' => $weight, 'width' => $width, 'slant' => $slant] as $label => $value) {
            if ($value !== null && strlen($value) > self::DESCRIPTOR_MAX_LENGTH) {
                throw new InvalidArgumentException(
                    sprintf('%s descriptor must be at most %d characters.', ucfirst($label), self::DESCRIPTOR_MAX_LENGTH),
                );
            }
        }

        if ($style !== null && strlen($style) > self::STYLE_MAX_LENGTH) {
            throw new InvalidArgumentException(
                'Style must be at most ' . self::STYLE_MAX_LENGTH . ' characters.',
            );
        }

        if ($sortOrder < 0) {
            throw new InvalidArgumentException('Sort order must be non-negative.');
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            fontFamilyId: (int) ($row['font_family_id'] ?? 0),
            name: (string) ($row['name'] ?? ''),
            weight: isset($row['weight']) && $row['weight'] !== null ? (string) $row['weight'] : null,
            width: isset($row['width']) && $row['width'] !== null ? (string) $row['width'] : null,
            slant: isset($row['slant']) && $row['slant'] !== null ? (string) $row['slant'] : null,
            style: isset($row['style']) && $row['style'] !== null ? (string) $row['style'] : null,
            sortOrder: (int) ($row['sort_order'] ?? 0),
            createdAt: isset($row['created_at']) && $row['created_at'] !== null ? (string) $row['created_at'] : null,
            updatedAt: isset($row['updated_at']) && $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function reconstruct(array $row): self
    {
        return self::fromRow($row);
    }

    /**
     * New style row appended at the end of the family's order (CAT-002);
     * the use case passes nextSort = repository max sort + 1.
     */
    public static function draft(
        int $fontFamilyId,
        string $name,
        int $nextSort,
        ?string $weight = null,
        ?string $width = null,
        ?string $slant = null,
        ?string $style = null,
    ): self {
        return new self(null, $fontFamilyId, $name, $weight, $width, $slant, $style, $nextSort, null, null);
    }

    /** Immutable copy with a new display position (ReorderFontStyles). */
    public function withSortOrder(int $sortOrder): self
    {
        return new self(
            $this->id,
            $this->fontFamilyId,
            $this->name,
            $this->weight,
            $this->width,
            $this->slant,
            $this->style,
            $sortOrder,
            $this->createdAt,
            $this->updatedAt,
        );
    }

    /**
     * @return array<string, string|int|null>
     */
    public function toRow(): array
    {
        return [
            'font_family_id' => $this->fontFamilyId,
            'name'            => $this->name,
            'weight'          => $this->weight,
            'width'           => $this->width,
            'slant'           => $this->slant,
            'style'           => $this->style,
            'sort_order'      => $this->sortOrder,
        ];
    }

    /**
     * @return array<string, mixed> ViewModel-safe payload
     */
    public function toArray(): array
    {
        return [
            'id'             => $this->id,
            'font_family_id' => $this->fontFamilyId,
            'name'           => $this->name,
            'weight'         => $this->weight,
            'width'          => $this->width,
            'slant'          => $this->slant,
            'style'          => $this->style,
            'sort_order'     => $this->sortOrder,
        ];
    }
}
