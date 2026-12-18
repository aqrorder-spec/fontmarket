<?php

declare(strict_types=1);

namespace Tests\Support\Notification;

use Modules\Identity\Application\Contracts\UserQueryInterface;
use Modules\Identity\Application\Queries\UserSummary;

/**
 * Fake Identity user query (buyer email lookup seam): a fixed id → UserSummary
 * map; find() misses return null so the dispatch handler's skip path is
 * exercisable.
 */
final class FakeUserQuery implements UserQueryInterface
{
    /** @param array<int, UserSummary> $users */
    public function __construct(private readonly array $users = [])
    {
    }

    /**
     * @param array<int|string, string> $emailsById
     */
    public static function withEmails(array $emailsById): self
    {
        $users = [];

        foreach ($emailsById as $id => $email) {
            $users[(int) $id] = new UserSummary((int) $id, (string) $email, ['buyer']);
        }

        return new self($users);
    }

    public function find(int $id): ?UserSummary
    {
        return $this->users[$id] ?? null;
    }
}
