<?php

declare(strict_types=1);

namespace Modules\Creator\Domain\Contracts;

use Modules\Creator\Domain\Entities\CreatorPayoutProfile;

/**
 * Creator payout profile persistence contract (CRT-005).
 *
 * Implementations: Modules\Creator\Infrastructure\Repositories\CreatorPayoutProfileRepository —
 * the ONLY place where sensitive fields are encrypted (service('encrypter'))
 * on write and decrypted on read. Plaintext never leaves the repository
 * boundary in persisted form, never enters logs/audit/ViewModels.
 */
interface CreatorPayoutProfileRepositoryInterface
{
    /**
     * Upsert by user_id (one payout profile per creator). Encrypts the
     * sensitive fields at rest and returns the entity with ids/timestamps.
     */
    public function save(CreatorPayoutProfile $profile): CreatorPayoutProfile;

    /**
     * Load a user's payout profile (decrypts sensitive fields for the
     * in-memory entity). Null when none saved yet.
     */
    public function findByUserId(int $userId): ?CreatorPayoutProfile;

    /**
     * True when a saved payout profile exists — used for the "saved" state
     * display without decrypting anything (CRT-005 display rule).
     */
    public function existsForUser(int $userId): bool;
}
