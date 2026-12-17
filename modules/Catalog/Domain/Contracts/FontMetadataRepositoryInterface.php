<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Contracts;

use Modules\Catalog\Domain\Entities\FontMetadata;

/**
 * Glyph/language metadata persistence contract (CAT-004, SHOULD: metadata
 * recorded together with its source — 'creator_input' via the creator
 * surface, 'analysis' via the Asset module pipeline later).
 *
 * One row per family (UNIQUE font_family_id): upsert semantics.
 *
 * Implementations: Modules\Catalog\Infrastructure\Repositories\FontMetadataRepository.
 */
interface FontMetadataRepositoryInterface
{
    /** Insert-or-update the family's metadata row (inside the caller's transaction). */
    public function upsert(FontMetadata $metadata): void;

    /** The family's metadata row, or null when none recorded yet. */
    public function findByFamily(int $fontFamilyId): ?FontMetadata;
}
