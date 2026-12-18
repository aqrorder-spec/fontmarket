<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Queries;

use Modules\Identity\Application\Contracts\UserQueryInterface;
use Modules\Identity\Infrastructure\ShieldUserRepository;

/**
 * Cross-module user read service (PRD §8.3). Reads through the Shield seam
 * only — no Shield type ever leaks past this class.
 *
 * @covers PRD AUTH-004 (identity data served to authorized module consumers)
 */
final class UserQuery implements UserQueryInterface
{
    public function __construct(private readonly ShieldUserRepository $users)
    {
    }

    public function find(int $id): ?UserSummary
    {
        $email = $this->users->emailOf($id);

        if ($email === null) {
            return null;
        }

        return new UserSummary($id, $email, $this->users->groupsOf($id));
    }
}
