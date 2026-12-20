<?php

declare(strict_types=1);

namespace Tests\Support\Identity;

use Modules\Identity\Domain\Contracts\UserProfileRepositoryInterface;
use Modules\Identity\Domain\Entities\UserProfile;

/**
 * In-memory UserProfileRepositoryInterface fake (unit lanes): one optional
 * profile row keyed by user id.
 */
final class InMemoryUserProfileRepository implements UserProfileRepositoryInterface
{
    /** @var array<int, UserProfile> */
    public array $rows = [];

    public function findByUserId(int $userId): ?UserProfile
    {
        return $this->rows[$userId] ?? null;
    }

    public function add(UserProfile $profile): UserProfile
    {
        $this->rows[$profile->userId] = $profile;

        return $profile;
    }

    public function update(UserProfile $profile): void
    {
        $this->rows[$profile->userId] = $profile;
    }
}
