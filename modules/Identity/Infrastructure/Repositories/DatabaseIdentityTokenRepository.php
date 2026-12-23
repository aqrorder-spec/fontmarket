<?php

declare(strict_types=1);

namespace Modules\Identity\Infrastructure\Repositories;

use Modules\Identity\Domain\Contracts\IdentityTokenRepositoryInterface;
use Modules\Identity\Domain\Entities\IdentityToken;
use Modules\Identity\Infrastructure\Models\IdentityTokenModel;

/**
 * Repository implementation for `identity_tokens` (Domain contract).
 *
 * Reads use an EXPLICIT column projection (PRD §27.2 no SELECT *) and
 * hydrate through IdentityToken::fromRow — the same driver-safe typed
 * coercion pattern as UserProfileRepository.
 */
final class DatabaseIdentityTokenRepository implements IdentityTokenRepositoryInterface
{
    private const COLUMNS = 'id, user_id, purpose, token_hash, expires_at, consumed_at, created_at';

    public function __construct(private readonly IdentityTokenModel $model)
    {
    }

    public function add(IdentityToken $token): IdentityToken
    {
        $id = $this->model->insert($token->toRow(), true);

        if ($id === false) {
            throw new \RuntimeException('identity_tokens insert failed.');
        }

        $token->id = (int) $id;

        return $token;
    }

    public function findByHash(string $tokenHash): ?IdentityToken
    {
        /** @var array<string, mixed>|null $row */
        $row = $this->model
            ->select(self::COLUMNS)
            ->where('token_hash', $tokenHash)
            ->asArray()
            ->first();

        return $row === null ? null : IdentityToken::fromRow($row);
    }

    public function markConsumed(int $id, string $consumedAt): bool
    {
        if ($id <= 0) {
            return false;
        }

        // AUTH-001 (wave 3): atomic single-use consumption — the UPDATE
        // carries `WHERE consumed_at IS NULL`, so exactly ONE of two
        // parallel requests with the same token lands the consumption.
        $this->model->builder()
            ->where('id', $id)
            ->where('consumed_at', null)
            ->update(['consumed_at' => $consumedAt]);

        return $this->model->db()->affectedRows() > 0;
    }

    public function deletePending(int $userId, string $purpose): void
    {
        $this->model
            ->where('user_id', $userId)
            ->where('purpose', $purpose)
            ->where('consumed_at', null)
            ->delete();
    }
}
