<?php

declare(strict_types=1);

namespace Modules\Catalog\Infrastructure\Repositories;

use Modules\Catalog\Domain\Contracts\FontStyleRepositoryInterface;
use Modules\Catalog\Domain\Entities\FontStyle;
use Modules\Catalog\Infrastructure\Models\FontStylesModel;

/**
 * CI4 implementation of the font style repository (CAT-002).
 *
 * Family listings are ordered by (sort_order, id) — deterministic display
 * order with a stable tie-breaker (PRD §27.2).
 *
 * @covers CAT-002
 */
final class FontStyleRepository implements FontStyleRepositoryInterface
{
    private const PROJECTION = 'id, font_family_id, name, weight, width, slant, style, sort_order, created_at, updated_at';

    public function __construct(private readonly FontStylesModel $model)
    {
    }

    public function insert(FontStyle $style): int
    {
        $this->model->insert($style->toRow());

        return (int) $this->model->getInsertID();
    }

    public function updateSortOrder(int $styleId, int $sortOrder): void
    {
        $this->model->update($styleId, ['sort_order' => $sortOrder]);
    }

    public function findById(int $id): ?FontStyle
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('id', $id)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : FontStyle::fromRow($row);
    }

    public function listByFamily(int $fontFamilyId): array
    {
        $rows = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('font_family_id', $fontFamilyId)
            ->orderBy('sort_order', 'ASC')
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): FontStyle => FontStyle::fromRow($row),
            $rows,
        );
    }

    public function maxSortOrder(int $fontFamilyId): int
    {
        $row = $this->model->builder()
            ->selectMax('sort_order', 'max_sort')
            ->where('font_family_id', $fontFamilyId)
            ->get()
            ->getRowArray();

        return (int) ($row['max_sort'] ?? 0);
    }

    public function remove(int $styleId): void
    {
        // id is the primary key — the row is unique by construction. SQLite
        // rejects DELETE ... LIMIT outright (MySQL-only extension), so the
        // LIMIT is dropped for cross-engine parity (PRD §27.2 spirit).
        $this->model->builder()
            ->where('id', $styleId)
            ->delete();
    }
}
