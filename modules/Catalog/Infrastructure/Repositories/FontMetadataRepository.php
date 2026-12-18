<?php

declare(strict_types=1);

namespace Modules\Catalog\Infrastructure\Repositories;

use Modules\Catalog\Domain\Contracts\FontMetadataRepositoryInterface;
use Modules\Catalog\Domain\Entities\FontMetadata;
use Modules\Catalog\Infrastructure\Models\FontMetadataModel;

/**
 * CI4 implementation of the font metadata repository (CAT-004). Upsert
 * keyed on the UNIQUE font_family_id (one metadata row per family).
 *
 * @covers CAT-004
 */
final class FontMetadataRepository implements FontMetadataRepositoryInterface
{
    private const PROJECTION = 'id, font_family_id, classification, variable_axes, supported_scripts, '
        . 'supported_languages, glyph_coverage, opentype_features, metadata_source, created_at, updated_at';

    public function __construct(private readonly FontMetadataModel $model)
    {
    }

    public function upsert(FontMetadata $metadata): void
    {
        $existing = $this->model->builder()
            ->select('id')
            ->where('font_family_id', $metadata->fontFamilyId)
            ->limit(1)
            ->get()
            ->getRowArray();

        if ($existing === null) {
            $this->model->insert($metadata->toRow());

            return;
        }

        $this->model->update((int) $existing['id'], $metadata->toRow());
    }

    public function findByFamily(int $fontFamilyId): ?FontMetadata
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('font_family_id', $fontFamilyId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : FontMetadata::fromRow($row);
    }
}
