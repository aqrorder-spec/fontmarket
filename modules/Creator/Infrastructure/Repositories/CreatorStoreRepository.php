<?php

declare(strict_types=1);

namespace Modules\Creator\Infrastructure\Repositories;

use Modules\Creator\Domain\Contracts\CreatorStoreRepositoryInterface;
use Modules\Creator\Domain\Entities\CreatorStore;
use Modules\Creator\Domain\Enums\ApplicationStatus;
use Modules\Creator\Domain\Exceptions\CreatorNotFound;
use Modules\Creator\Infrastructure\Models\CreatorStoresModel;

/**
 * CI4 implementation of the creator store repository (CRT-002).
 *
 * Reads use explicit projections with fresh Query Builder instances; the
 * public read joins the approved-application existence check because
 * public visibility follows approval/policy (PRD CRT-002), not a store
 * column.
 *
 * @covers CRT-002 CRT-004
 */
final class CreatorStoreRepository implements CreatorStoreRepositoryInterface
{
    private const SELECT_COLUMNS = 'id, user_id, slug, display_name, tagline, bio, created_at, updated_at';

    private readonly CreatorStoresModel $model;

    public function __construct()
    {
        $this->model = new CreatorStoresModel();
    }

    public function insert(CreatorStore $store): CreatorStore
    {
        $this->model->insert([
            'user_id'      => $store->userId,
            'slug'         => $store->slug,
            'display_name' => $store->displayName,
            'tagline'      => $store->tagline,
            'bio'          => $store->bio,
        ]);

        $insertId = $this->model->getInsertID();

        return $this->findRowById((int) $insertId);
    }

    public function update(CreatorStore $store): void
    {
        $this->model->update($store->id, [
            'slug'         => $store->slug,
            'display_name' => $store->displayName,
            'tagline'      => $store->tagline,
            'bio'          => $store->bio,
        ]);
    }

    public function findByUserId(int $userId): ?CreatorStore
    {
        $row = db()->table('creator_stores')
            ->select(self::SELECT_COLUMNS)
            ->where('user_id', $userId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : CreatorStore::fromRow($row);
    }

    public function slugTakenByOther(string $slug, int $ownUserId): bool
    {
        $row = db()->table('creator_stores')
            ->select('id')
            ->where('slug', $slug)
            ->where('user_id !=', $ownUserId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row !== null;
    }

    public function findPublicBySlug(string $slug): ?array
    {
        // Store columns + approved-creator existence check in ONE bounded query
        // (no N+1; PRD §27.2 rule 4-5). Suspended/rejected owners stay hidden.
        $row = db()->table('creator_stores')
            ->select('creator_stores.user_id, creator_stores.slug, creator_stores.display_name, creator_stores.tagline, creator_stores.bio')
            ->join(
                'creator_applications',
                'creator_applications.user_id = creator_stores.user_id'
                    . ' AND creator_applications.status = ' . db()->escape(ApplicationStatus::APPROVED->value),
                'INNER',
            )
            ->where('creator_stores.slug', $slug)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : $row;
    }

    /**
     * Post-insert re-fetch (single bounded read) so the returned entity
     * carries id + DB timestamps.
     */
    private function findRowById(int $id): CreatorStore
    {
        $row = db()->table('creator_stores')
            ->select(self::SELECT_COLUMNS)
            ->where('id', $id)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row !== null
            ? CreatorStore::fromRow($row)
            : throw CreatorNotFound::forStoreId($id);
    }
}
