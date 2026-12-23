<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Time\Clock;
use Modules\Identity\Domain\Contracts\IdentityTokenRepositoryInterface;
use Modules\Identity\Domain\IdentityTokenPolicy;
use Modules\Identity\Domain\Entities\IdentityToken;
use Modules\Identity\Infrastructure\ShieldUserRepository;

/**
 * Consume a password-reset token and change the password (PRD AUTH-002).
 *
 * Policy checks (in order): the email must map to a user; the token hash
 * must map to a row; the row's purpose must be password_reset; it must be
 * unconsumed (single use); it must not be expired (inclusive bound). Only
 * then: the Shield seam re-hashes + persists the new password, the token
 * row is consumed and the user's pending reset rows are swept, and
 * 'identity.password_reset_completed' is audited.
 *
 * A persistence failure of the password change returns false WITHOUT
 * consuming the token (the user may retry with the same link); every
 * other failure also returns false and changes nothing — the caller
 * renders one generic expired/invalid message (AUTH-001 style).
 *
 * The old password becomes invalid immediately: Shield's session guard
 * re-hashes on credential check, and other sessions of the user are NOT
 * invalidated by this MVP (PRD-silent; recorded — global session
 * invalidation on password change is an owner-side hardening item).
 *
 * @covers PRD AUTH-002 AUTH-005
 */
final class ResetPassword
{
    public function __construct(
        private readonly ShieldUserRepository $users,
        private readonly IdentityTokenRepositoryInterface $tokens,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return bool TRUE when the token was valid and the password changed
     */
    public function handle(string $email, string $rawToken, string $newPassword): bool
    {
        $userId = $this->users->userIdByEmail($email);

        if ($userId === null) {
            return false;
        }

        $token = $this->tokens->findByHash(IdentityTokenPolicy::hashOf($rawToken));

        if ($token === null || $token->userId !== $userId || ! $this->isUsable($token)) {
            return false;
        }

        if (! $this->users->changePassword($userId, $newPassword)) {
            // Password persistence failed: keep the token usable for a retry.
            return false;
        }

        $now = $this->clock->now()->format('Y-m-d H:i:s');

        // Single use, ATOMICALLY (audit AUTH-001, wave 3): the conditional
        // consumption lands for exactly ONE of two parallel requests with
        // the same token — the loser reports the token as unusable (the
        // password change already happened through the winner).
        if (! $this->tokens->markConsumed($token->id, $now)) {
            return false;
        }

        // Winner's sweep: every other pending row is superseded.
        $this->tokens->deletePending($userId, IdentityTokenPolicy::PURPOSE_PASSWORD_RESET);

        $this->audit->record('identity.password_reset_completed', 'user', $userId, []);

        return true;
    }

    private function isUsable(IdentityToken $token): bool
    {
        if ($token->purpose !== IdentityTokenPolicy::PURPOSE_PASSWORD_RESET) {
            return false;
        }

        if ($token->consumedAt !== null) {
            return false;
        }

        return $token->expiresAt >= $this->clock->now()->format('Y-m-d H:i:s');
    }
}
