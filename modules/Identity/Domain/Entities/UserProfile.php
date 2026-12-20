<?php

declare(strict_types=1);

namespace Modules\Identity\Domain\Entities;

/**
 * User profile entity — PRD §4.1 ("Profile dan pengaturan akun", AUTH area)
 * backed by the `user_profiles` table (PRD §10.1).
 *
 * PRD §10.1 lists `user_profiles` as a logical entity but is SILENT on its
 * column set; the persisted columns here are the verified minimum for the
 * account/profile surface and are marked TBD in the migration.
 *
 * Hydration note (CI4 result layer): Infrastructure\Models\UserProfileModel
 * declares this class as $returnType, so the entity must stay
 * constructor-less with public properties; CI4 instantiates it with no
 * arguments during find()/first() hydration. Type coercion for explicit-
 * projection read paths is centralized in fromRow() (PRD §27.2).
 */
final class UserProfile
{
    public int $id = 0;

    /** Owning Shield user id (users.id, FK, UNIQUE — one row per user). */
    public int $userId = 0;

    /** @var string|null TBD (PRD silent §10.1): display name shown on the profile surface. */
    public ?string $displayName = null;

    /**
     * @var string|null 'Y-m-d H:i:s' — AUTH-002 email-verification state:
     * NULL until a valid email_verify token was consumed; the timestamp
     * records WHEN the address was verified.
     */
    public ?string $emailVerifiedAt = null;

    /** @var string|null 'Y-m-d H:i:s' string, set by the model timestamps (CONVENTIONS). */
    public ?string $createdAt = null;

    /** @var string|null 'Y-m-d H:i:s' string, set by the model timestamps (CONVENTIONS). */
    public ?string $updatedAt = null;

    /**
     * New profile row for a freshly registered user (RegisterUser use case).
     */
    public static function newForUser(int $userId, ?string $displayName = null): self
    {
        $profile             = new self();
        $profile->userId    = $userId;
        $profile->displayName = $displayName;

        return $profile;
    }

    /**
     * Coercive hydration from a database row (explicit column projection
     * read paths, PRD §27.2 — no SELECT * consumers).
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $profile              = new self();
        $profile->id          = (int) ($row['id'] ?? 0);
        $profile->userId      = (int) ($row['user_id'] ?? 0);
        $profile->displayName = isset($row['display_name']) && $row['display_name'] !== null
            ? (string) $row['display_name']
            : null;
        $profile->emailVerifiedAt = isset($row['email_verified_at']) && $row['email_verified_at'] !== null
            ? (string) $row['email_verified_at']
            : null;
        $profile->createdAt   = isset($row['created_at']) && $row['created_at'] !== null
            ? (string) $row['created_at']
            : null;
        $profile->updatedAt   = isset($row['updated_at']) && $row['updated_at'] !== null
            ? (string) $row['updated_at']
            : null;

        return $profile;
    }

    /**
     * Persistence shape (subset the model may write — $allowedFields mirrors it).
     *
     * @return array<string, mixed>
     */
    public function toRow(): array
    {
        return [
            'user_id'      => $this->userId,
            'display_name'      => $this->displayName,
            'email_verified_at' => $this->emailVerifiedAt,
        ];
    }
}
