<?php

declare(strict_types=1);

namespace Modules\Identity\Domain\Contracts;

use Modules\Identity\Domain\Entities\UserProfile;

/**
 * Identity-owned profile persistence contract (PRD §8.3: no other module
 * touches `user_profiles`; cross-module reads go through
 * Modules\Identity\Application\Contracts\UserQueryInterface instead).
 *
 * One profile row per user (UNIQUE user_id, enforced by the migration).
 */
interface UserProfileRepositoryInterface
{
    /**
     * Explicit-projection read of the profile row for a user id.
     */
    public function findByUserId(int $userId): ?UserProfile;

    /**
     * Creates the profile row; returns the entity with the assigned id.
     * Idempotent per user at the DB level (UNIQUE user_id).
     */
    public function add(UserProfile $profile): UserProfile;

    /**
     * Persists changes to an existing profile row (identified by $profile->id).
     */
    public function update(UserProfile $profile): void;
}
