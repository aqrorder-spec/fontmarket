<?php

declare(strict_types=1);

namespace Modules\Identity\Domain\Contracts;

use Modules\Identity\Domain\Entities\IdentityToken;

/**
 * Persistence contract for `identity_tokens` (AUTH-002 token mechanism;
 * Identity-owned table — PRD §8.3: no other module touches it).
 *
 * Implementation notes:
 *   - `token_hash` is UNIQUE at the DB level; a second issue of the same
 *     random value is impossible in practice (256-bit collision);
 *   - "pending" = a row with consumed_at NULL for that (user, purpose);
 *     the issue path deletes pending rows first, so at most ONE active
 *     token exists per (user, purpose) at any time;
 *   - expiry is compared by the APPLICATION layer against expires_at
 *     (inclusive bound) — the repository does no clock work.
 */
interface IdentityTokenRepositoryInterface
{
    /**
     * Inserts the token row; returns the entity with its assigned id.
     */
    public function add(IdentityToken $token): IdentityToken;

    /**
     * Finds a token row by its hash (globally unique). Returns the row
     * whatever its consumed/expired state — policy evaluation (purpose,
     * consumption, expiry) is the application layer's job.
     */
    public function findByHash(string $tokenHash): ?IdentityToken;

    /**
     * Marks a row consumed ('now' passed in by the caller — clock stays
     * injectable) — an ATOMIC single-use consumption (audit AUTH-001,
     * wave 3): the UPDATE is conditional on `consumed_at IS NULL`; zero
     * affected rows -> false, a parallel request already consumed this
     * token (the caller treats false as "token no longer usable").
     */
    public function markConsumed(int $id, string $consumedAt): bool;

    /**
     * Deletes every UNCONSUMED row for the (user, purpose) — the
     * single-active-token invariant plus the post-consumption sweep.
     */
    public function deletePending(int $userId, string $purpose): void;
}
