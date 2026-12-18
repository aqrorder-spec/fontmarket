<?php

declare(strict_types=1);

namespace Modules\Creator\Domain\Contracts;

use Modules\Creator\Domain\Entities\CreatorStore;

/**
 * Creator store persistence contract (CRT-002).
 *
 * Implementations: Modules\Creator\Infrastructure\Repositories\CreatorStoreRepository.
 * Public visibility is resolved by joining approved applications
 * (PRD CRT-002: public status follows approval/policy).
 */
interface CreatorStoreRepositoryInterface
{
    /** Insert a new store row and return it with id + timestamps set. */
    public function insert(CreatorStore $store): CreatorStore;

    /** Persist a profile update for an existing store (ownership checked in use case). */
    public function update(CreatorStore $store): void;

    /** The single store owned by a user, if any (one store per creator). */
    public function findByUserId(int $userId): ?CreatorStore;

    /**
     * True when another user's store already claims the slug
     * (uniqueness scoped to the table; DB unique index is the backstop).
     */
    public function slugTakenByOther(string $slug, int $ownUserId): bool;

    /**
     * Public read projection for /creators/{slug}: store columns joined with
     * an approved-application existence check. Returns the raw projection row
     * (user_id, slug, display_name, tagline, bio) or null when the store is
     * absent or the owner is not an approved (visible) creator.
     *
     * @return array<string, mixed>|null
     */
    public function findPublicBySlug(string $slug): ?array;
}
