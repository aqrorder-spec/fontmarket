<?php

declare(strict_types=1);

namespace Modules\Identity\Infrastructure;

use Modules\Identity\Domain\Contracts\UserProfileRepositoryInterface;
use Modules\Identity\Domain\Entities\UserProfile;
use Modules\Identity\Infrastructure\Models\UserProfileModel;

/**
 * Repository implementation for `user_profiles` (Domain contract).
 *
 * Reads use an EXPLICIT column projection (PRD §27.2 no SELECT *) and
 * hydrate through UserProfile::fromRow — driver-safe typed coercion — rather
 * than relying on entity hydration of the CI4 result layer.
 */
final class UserProfileRepository implements UserProfileRepositoryInterface
{
    private const COLUMNS = 'id, user_id, display_name, email_verified_at, created_at, updated_at';

    public function __construct(private readonly UserProfileModel $model)
    {
    }

    public function findByUserId(int $userId): ?UserProfile
    {
        /** @var array<string, mixed>|null $row */
        $row = $this->model
            ->select(self::COLUMNS)
            ->where('user_id', $userId)
            ->asArray()
            ->first();

        return $row === null ? null : UserProfile::fromRow($row);
    }

    public function add(UserProfile $profile): UserProfile
    {
        $id = $this->model->insert($profile->toRow(), true);

        if ($id === false) {
            throw new \RuntimeException('user_profiles insert failed.');
        }

        $profile->id = (int) $id;

        return $profile;
    }

    public function update(UserProfile $profile): void
    {
        if ($profile->id <= 0) {
            throw new \RuntimeException('Cannot update a user_profiles row without an id.');
        }

        $ok = $this->model->update($profile->id, $profile->toRow());

        if (! $ok) {
            throw new \RuntimeException('user_profiles update failed.');
        }
    }
}
