<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Contracts;

use Modules\Catalog\Domain\Entities\FontStyle;

/**
 * Font style persistence contract (CAT-002: styles belong to a family and
 * carry an adjustable display order).
 *
 * Implementations: Modules\Catalog\Infrastructure\Repositories\FontStyleRepository.
 */
interface FontStyleRepositoryInterface
{
    /** Insert a new style row; returns the new id. */
    public function insert(FontStyle $style): int;

    /** Persist a sort-order change (ReorderFontStyles). */
    public function updateSortOrder(int $styleId, int $sortOrder): void;

    /** Find one style by primary key. */
    public function findById(int $id): ?FontStyle;

    /**
     * All styles of a family ordered by display order (sort_order ASC,
     * id ASC deterministic tie-break — CAT-002).
     *
     * @return list<FontStyle>
     */
    public function listByFamily(int $fontFamilyId): array;

    /** Highest sort order currently used inside a family (0 when none). */
    public function maxSortOrder(int $fontFamilyId): int;

    /** Remove a style row from the family (draft-only edits, CAT-002). */
    public function remove(int $styleId): void;
}
