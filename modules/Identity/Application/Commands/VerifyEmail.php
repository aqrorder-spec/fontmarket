<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Time\Clock;
use Modules\Identity\Domain\Contracts\IdentityTokenRepositoryInterface;
use Modules\Identity\Domain\Contracts\UserProfileRepositoryInterface;
use Modules\Identity\Domain\IdentityTokenPolicy;
use Modules\Identity\Domain\Entities\IdentityToken;
use Modules\Identity\Infrastructure\DatabaseProvider;
use RuntimeException;
use Throwable;

/**
 * Consume an email-verification token (PRD AUTH-002).
 *
 * Policy checks (in order): the hash must map to a row; the row's purpose
 * must be email_verify; it must be unconsumed (single use); it must not
 * be expired (inclusive bound).
 *
 * The mutation phase is ONE serialized database transaction (FM-ST-15,
 * STOREFRONT Batch F, work order 2026-12-26 — the ResetPassword/FM-ST-03
 * shape): the ATOMIC conditional consumption is the FIRST write — the
 * row-lock CLAIM. A parallel request carrying the same token blocks on
 * the row lock, then reads consumed_at NOT NULL (zero affected rows ->
 * false) and returns BEFORE any further write of its own can interleave,
 * so exactly ONE of the two requests verifies. The winner's sweep, the
 * profile stamp and the success audit run inside the SAME transaction:
 * a profile-persistence failure throws inside transact() and the whole
 * transaction rolls back — the claim is undone (the same link stays
 * retryable), the sweep is undone, and no audit row persists. A MISSING
 * profile row is a consistency FAILURE (never a silent success): the
 * claim rolls back and the caller renders the generic rejection.
 *
 * The success audit rides the transaction: AuditWriterInterface is
 * contractually safe to call inside an open transaction and
 * DatabaseAuditWriter inserts via the SHARED connection that joins the
 * caller's transaction — the audit row rolls back with the state
 * change (the work order's same-connection rule; the RegisterUser
 * audit-after-commit posture belongs to commands whose audit follows
 * the commit, not to this atomicity requirement).
 *
 * Failures return false and change NOTHING — the caller renders the
 * same generic expired/invalid message as the reset surface (AUTH-001
 * style: no information about which check failed).
 *
 * @covers PRD AUTH-002 AUTH-005
 */
final class VerifyEmail
{
    public function __construct(
        private readonly IdentityTokenRepositoryInterface $tokens,
        private readonly UserProfileRepositoryInterface $profiles,
        private readonly DatabaseProvider $database,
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

        try {
            return $this->database->transact(function () use ($token, $now): bool {
                // FM-ST-15: CLAIM FIRST — the atomic single-use consumption
                // (UPDATE ... WHERE consumed_at IS NULL) is the row-lock
                // claim; the loser of two parallel requests lands ZERO
                // affected rows and returns with NO write of its own (its
                // sweep, stamp and audit never run).
                if (! $this->tokens->markConsumed($token->id, $now)) {
                    return false;
                }

                // Winner's sweep: every other pending row is superseded —
                // inside the SAME transaction (a rollback restores them).
                $this->tokens->deletePending($token->userId, IdentityTokenPolicy::PURPOSE_EMAIL_VERIFY);

                $profile = $this->profiles->findByUserId($token->userId);

                if ($profile === null) {
                    // A user row without its profile is a consistency
                    // failure — never a silent success: the exception
                    // escapes the callback so transact() rolls the CLAIM
                    // back (the token stays retryable).
                    throw new RuntimeException('verification profile row is missing');
                }

                if ($profile->emailVerifiedAt === null) {
                    $profile->emailVerifiedAt = $now;
                    $this->profiles->update($profile);
                }

                // The success audit rides the SAME transaction (the
                // shared-connection writer): a rollback takes the audit
                // row with the state change.
                $this->audit->record('identity.email_verified', 'user', $token->userId, []);

                return true;
            });
        } catch (Throwable $failure) {
            // Rolled back by transact(); the caller renders the same
            // generic failure as any other unusable token (AUTH-001).
            // Correlation-safe context only: the user id + the failure
            // message — never the raw token, the email address or any
            // secret.
            log_message('error', '[identity] email verification transaction failed for user #{id}: {msg}', [
                'id'  => $token->userId,
                'msg' => $failure->getMessage(),
            ]);

            return false;
        }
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
