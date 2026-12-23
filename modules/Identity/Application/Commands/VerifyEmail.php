<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Time\Clock;
use Modules\Identity\Domain\Contracts\IdentityTokenRepositoryInterface;
use Modules\Identity\Domain\Contracts\UserProfileRepositoryInterface;
use Modules\Identity\Domain\IdentityTokenPolicy;
use Modules\Identity\Domain\Entities\IdentityToken;

/**
 * Consume an email-verification token (PRD AUTH-002).
 *
 * Policy checks (in order): the hash must map to a row; the row's purpose
 * must be email_verify; it must be unconsumed (single use); it must not
 * be expired (inclusive bound). Only then: mark the row consumed, sweep
 * the user's remaining pending rows, stamp user_profiles.email_verified_at
 * and audit 'identity.email_verified'.
 *
 * Failures return false and change NOTHING — the caller renders the same
 * generic expired/invalid message as the reset surface (AUTH-001 style:
 * no information about which check failed).
 *
 * @covers PRD AUTH-002 AUTH-005
 */
final class VerifyEmail
{
    public function __construct(
        private readonly IdentityTokenRepositoryInterface $tokens,
        private readonly UserProfileRepositoryInterface $profiles,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    public function handle(string $rawToken): bool
    {
        $token = $this->tokens->findByHash(IdentityTokenPolicy::hashOf($rawToken));

        if ($token === null || ! $this->isUsable($token, IdentityTokenPolicy::PURPOSE_EMAIL_VERIFY)) {
            return false;
        }

        $now = $this->clock->now()->format('Y-m-d H:i:s');

        // Single use, ATOMICALLY (audit AUTH-001, wave 3): exactly ONE of
        // two parallel verification requests lands the consumption.
        if (! $this->tokens->markConsumed($token->id, $now)) {
            return false;
        }

        // Winner's sweep: every other pending row is superseded.
        $this->tokens->deletePending($token->userId, IdentityTokenPolicy::PURPOSE_EMAIL_VERIFY);

        $profile = $this->profiles->findByUserId($token->userId);

        if ($profile === null) {
            log_message('error', '[identity] verified token for user #{id} without a profile row.', [
                'id' => $token->userId,
            ]);

            return true; // token consumed; profile row is reconciled at registration
        }

        if ($profile->emailVerifiedAt === null) {
            $profile->emailVerifiedAt = $now;
            $this->profiles->update($profile);
        }

        $this->audit->record('identity.email_verified', 'user', $token->userId, []);

        return true;
    }

    /**
     * Purpose + single-use + expiry gate (inclusive expiry bound).
     */
    private function isUsable(IdentityToken $token, string $purpose): bool
    {
        if ($token->purpose !== $purpose) {
            return false;
        }

        if ($token->consumedAt !== null) {
            return false;
        }

        return $token->expiresAt >= $this->clock->now()->format('Y-m-d H:i:s');
    }
}
