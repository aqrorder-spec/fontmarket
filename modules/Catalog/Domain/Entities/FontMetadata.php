<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Entities;

use InvalidArgumentException;
use Modules\Catalog\Domain\Enums\Classification;
use Modules\Catalog\Domain\Enums\MetadataSource;

/**
 * Glyph/language coverage metadata for a font family (CAT-004, SHOULD).
 *
 * Acceptance: metadata may come from validated creator input OR from an
 * analysis process — the source is recorded (metadata_source column).
 * The structured fields (variable axes, scripts, languages, glyph
 * coverage, OpenType features) are stored as JSON strings; JSON shape
 * validation happens in the SaveFontMetadata use case, so this entity
 * only carries the recorded values plus the source stamp.
 *
 * Pure PHP (no CI4 dependencies) per ARCHITECTURE.md Domain layering.
 *
 * @covers CAT-004
 */
final class FontMetadata
{
    private function __construct(
        public readonly ?int $id,
        public readonly int $fontFamilyId,
        public readonly Classification $classification,
        public readonly ?string $variableAxes,
        public readonly ?string $supportedScripts,
        public readonly ?string $supportedLanguages,
        public readonly ?string $glyphCoverage,
        public readonly ?string $opentypeFeatures,
        public readonly MetadataSource $metadataSource,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
    ) {
        if ($variableAxes !== null && $variableAxes !== '' && json_decode($variableAxes) === null
            && json_last_error() !== JSON_ERROR_NONE
        ) {
            throw new InvalidArgumentException('Variable axes must be valid JSON.');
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
            classification: Classification::from((string) ($row['classification'] ?? Classification::OTHER->value)),
            variableAxes: isset($row['variable_axes']) && $row['variable_axes'] !== null ? (string) $row['variable_axes'] : null,
            supportedScripts: isset($row['supported_scripts']) && $row['supported_scripts'] !== null ? (string) $row['supported_scripts'] : null,
            supportedLanguages: isset($row['supported_languages']) && $row['supported_languages'] !== null ? (string) $row['supported_languages'] : null,
            glyphCoverage: isset($row['glyph_coverage']) && $row['glyph_coverage'] !== null ? (string) $row['glyph_coverage'] : null,
            opentypeFeatures: isset($row['opentype_features']) && $row['opentype_features'] !== null ? (string) $row['opentype_features'] : null,
            metadataSource: MetadataSource::from((string) ($row['metadata_source'] ?? MetadataSource::CREATOR_INPUT->value)),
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
     * New metadata state before first persistence. The creator path always
     * stamps CREATOR_INPUT; the 'analysis' source is reserved for the Asset
     * module's automated pipeline (CAT-004 acceptance).
     */
    public static function draft(
        int $fontFamilyId,
        string $classification,
        ?string $variableAxes = null,
        ?string $supportedScripts = null,
        ?string $supportedLanguages = null,
        ?string $glyphCoverage = null,
        ?string $opentypeFeatures = null,
        MetadataSource $source = MetadataSource::CREATOR_INPUT,
    ): self {
        return new self(
            null,
            $fontFamilyId,
            Classification::from($classification),
            $variableAxes,
            $supportedScripts,
            $supportedLanguages,
            $glyphCoverage,
            $opentypeFeatures,
            $source,
            null,
            null,
        );
    }

    /**
     * @return array<string, string|int|null>
     */
    public function toRow(): array
    {
        return [
            'font_family_id'     => $this->fontFamilyId,
            'classification'     => $this->classification->value,
            'variable_axes'      => $this->variableAxes,
            'supported_scripts'  => $this->supportedScripts,
            'supported_languages' => $this->supportedLanguages,
            'glyph_coverage'     => $this->glyphCoverage,
            'opentype_features'  => $this->opentypeFeatures,
            'metadata_source'    => $this->metadataSource->value,
        ];
    }

    /**
     * @return array<string, mixed> ViewModel-safe payload (decoded JSON shapes)
     */
    public function toArray(): array
    {
        return [
            'id'                 => $this->id,
            'font_family_id'     => $this->fontFamilyId,
            'classification'     => $this->classification->value,
            'variable_axes'      => $this->decode($this->variableAxes),
            'supported_scripts'  => $this->decode($this->supportedScripts),
            'supported_languages' => $this->decode($this->supportedLanguages),
            'glyph_coverage'     => $this->decode($this->glyphCoverage),
            'opentype_features'  => $this->decode($this->opentypeFeatures),
            'metadata_source'    => $this->metadataSource->value,
        ];
    }

    private function decode(?string $json): mixed
    {
        if ($json === null || $json === '') {
            return null;
        }

        // PM-RIDER-03 (PM3-CAT-07): the decode gate — the five JSON
        // columns are list-shaped by encode-on-write; a scalar decode
        // (a hand-edited row, a truncated prefix) answers null rather
        // than leaking the scalar through the ViewModel contract.
        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : null;
    }
}
