<?php

declare(strict_types=1);

namespace Tests\Support\Identity;

use Modules\Identity\Domain\Contracts\IdentityTokenRepositoryInterface;
use Modules\Identity\Domain\Entities\IdentityToken;

/**
 * In-memory IdentityTokenRepositoryInterface fake (unit lanes): rows in a
 * keyed array; consumption + pending-delete mirror the SQL semantics so
 * the application commands' policy gate is testable without a database.
 */
final class InMemoryIdentityTokenRepository implements IdentityTokenRepositoryInterface
{
    /** @var array<int, IdentityToken> */
    public array $rows = [];

    private int $sequence = 0;

    public function add(IdentityToken $token): IdentityToken
    {
        $token->id = ++$this->sequence;
        $this->rows[$token->id] = clone $token;

        return $token;
    }

    public function findByHash(string $tokenHash): ?IdentityToken
    {
        foreach ($this->rows as $row) {
            if ($row->tokenHash === $tokenHash) {
                return clone $row;
            }
        }

        return null;
    }

    public function markConsumed(int $id, string $consumedAt): bool
    {
        // AUTH-001 (wave 3): atomic single-use consumption — a row already
        // consumed (by a parallel request) refuses the second consumption.
        if ($id <= 0 || ! isset($this->rows[$id]) || $this->rows[$id]->consumedAt !== null) {
            return false;
        }

        $this->rows[$id]->consumedAt = $consumedAt;

        return true;
    }

    public function deletePending(int $userId, string $purpose): void
    {
        foreach ($this->rows as $id => $row) {
            if ($row->userId === $userId && $row->purpose === $purpose && $row->consumedAt === null) {
                unset($this->rows[$id]);
            }
        }
    }
}
