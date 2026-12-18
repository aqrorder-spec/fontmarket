<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Asset\Domain\Entities\Asset;

/**
 * Repository contract for the `assets` table (PRD §10.2).
 *
 * CI4 Model implementation lives in Infrastructure; integration tests bind
 * in-memory fakes (Tests\Support\Asset\FakeAssetRepository).
 *
 * @covers STR-001 STR-007
 */
interface AssetRepositoryInterface
{
    /** Insert a new asset row; returns the stored entity (id assigned). */
    public function insert(Asset $asset): Asset;

    /** Update owner/class/kind/current-version pointer columns. */
    public function update(Asset $asset): void;

    public function findById(int $id): ?Asset;

    /**
     * Ownership-scoped read (IDOR guard anchor): null unless the asset
     * belongs to the given user.
     */
    public function findByIdForOwner(int $id, int $ownerId): ?Asset;

    /**
     * Creator-area listing (paginated, deterministic id tie-breaker,
     * explicit column projection — PRD §27.2 rules 3/6-7).
     *
     * @return PageResult<Asset>
     */
    public function listByOwner(int $ownerId, PageRequest $pageRequest): PageResult;
}
