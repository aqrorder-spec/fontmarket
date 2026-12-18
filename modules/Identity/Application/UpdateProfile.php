<?php

declare(strict_types=1);

namespace Modules\Identity\Application;

use Common\Contracts\AuditWriterInterface;
use Modules\Identity\Domain\Contracts\UserProfileRepositoryInterface;
use Modules\Identity\Domain\Entities\UserProfile;

/**
 * Self-service profile update (PRD §4.1 "Profile dan pengaturan akun").
 *
 * Session-only use case: the actor id IS the profile owner — ownership is
 * inherent by construction (IDOR-safe by design, RBAC-REQ-04); the caller
 * obtains the user id from the request-scoped ActorContext, never from
 * request input. No permission check applies beyond being authenticated
 * (buyers "account self-manage" — permission-matrix).
 *
 * @covers PRD AUTH-005 (important account change audited)
 */
final class UpdateProfile
{
    public function __construct(
        private readonly UserProfileRepositoryInterface $profiles,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @param string|null $displayName validated presentation input; null/'' clears it.
     */
    public function handle(int $userId, ?string $displayName): void
    {
        $profile = $this->profiles->findByUserId($userId);

        if ($profile === null) {
            // Defensive: RegisterUser guarantees the row; heal if missing.
            $profile = UserProfile::newForUser($userId, $displayName);
            $this->profiles->add($profile);
        } else {
            $profile->displayName = $displayName;
            $this->profiles->update($profile);
        }

        // AUTH-005: account change audited, no secrets in the context.
        $this->audit->record('identity.profile_updated', 'user', $userId, [
            'display_name_set' => $displayName !== null && $displayName !== '',
        ]);
    }
}
