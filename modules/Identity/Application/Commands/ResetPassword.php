<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Time\Clock;
use Modules\Identity\Domain\Contracts\IdentityTokenRepositoryInterface;
use Modules\Identity\Domain\IdentityTokenPolicy;
use Modules\Identity\Domain\Entities\IdentityToken;
use Modules\Identity\Infrastructure\DatabaseProvider;
use Modules\Identity\Infrastructure\ShieldUserRepository;
use RuntimeException;
use Throwable;

/**
 * Consume a password-reset token and change the password (PRD AUTH-002).
 *
 * Policy checks (in order): the email must map to a user; the token hash
 * must map to a row; the row's purpose must be password_reset; it must be
 * unconsumed (single use); it must not be expired (inclusive bound).
 *
 * The mutation phase is ONE serialized database transaction (FM-ST-03,
 * storefront re-audit 2026-12-26): the ATOMIC conditional consumption is
 * the FIRST write — the row-lock CLAIM. A parallel request carrying the
 * same token blocks on the row lock, then reads consumed_at NOT NULL
 * (zero affected rows -> false) and returns BEFORE any password write of
 * its own can interleave, so exactly ONE of the two requests changes the
 * password and the PERSISTED password is always the successful request's.
 * A password-persistence failure throws inside the transaction: the whole
 * transaction rolls back — the claim is undone and the same link stays
 * retryable. The winner's sweep and the completed audit follow the commit
 * (the RegisterUser audit-after-commit precedent). The serialized invariant
 * is proven end-to-end against real MySQL by the concurrency lane
 * (tests/mysql-concurrency/ResetPasswordConcurrencyTest.php).
 *
 * The old password becomes invalid immediately: Shield's session guard
 * re-hashes on credential check, and other sessions of the user are NOT
 * invalidated by this MVP (PRD-silent; recorded — global session
 * invalidation on password change is an owner-side hardening item,
 * re-audit FM-ST-06).
 *
 * @covers PRD AUTH-002 AUTH-005
 */
final class ResetPassword
{
    public function __construct(
        private readonly ShieldUserRepository $users,
        private readonly IdentityTokenRepositoryInterface $tokens,
        private readonly DatabaseProvider $database,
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

        $now = $this->clock->now()->format('Y-m-d H:i:s');

        try {
            $changed = $this->database->transact(function () use ($token, $userId, $newPassword, $now): bool {
                // FM-ST-03: CLAIM FIRST — the atomic single-use consumption
                // (UPDATE ... WHERE consumed_at IS NULL) is the row-lock
                // claim. The loser of two parallel requests lands ZERO
                // affected rows and returns with NO write of its own (its
                // password is never persisted).
                if (! $this->tokens->markConsumed($token->id, $now)) {
                    return false;
                }

                if (! $this->users->changePassword($userId, $newPassword)) {
                    // Persistence failure: throw so transact() rolls the
                    // claim back — the token stays usable for a retry.
                    throw new RuntimeException('password persistence failed');
                }

                // Winner's sweep: every other pending row is superseded.
                $this->tokens->deletePending($userId, IdentityTokenPolicy::PURPOSE_PASSWORD_RESET);

                return true;
            });
        } catch (Throwable $failure) {
            // Rolled back by transact(); the caller renders the same
            // generic failure as any other unusable token (AUTH-001).
            log_message('error', '[identity] reset transaction failed for user #{id}: {msg}', [
                'id'  => $userId,
                'msg' => $failure->getMessage(),
            ]);

            return false;
        }

        if (! $changed) {
            return false;
        }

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
