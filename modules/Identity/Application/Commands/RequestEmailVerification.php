<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Contracts\EmailSenderInterface;
use Common\Time\Clock;
use Modules\Identity\Domain\Contracts\IdentityTokenRepositoryInterface;
use Modules\Identity\Domain\Contracts\UserProfileRepositoryInterface;
use Modules\Identity\Domain\Entities\IdentityToken;
use Modules\Identity\Domain\Exceptions\IdentityTokenAlreadyPending;
use Modules\Identity\Domain\IdentityTokenPolicy;
use Modules\Identity\Infrastructure\ShieldUserRepository;
use Throwable;

/**
 * Issue an email-verification token and deliver the link (PRD AUTH-002).
 *
 * Flow: already-verified users are a no-op (idempotent); every other
 * request first deletes the user's PENDING email_verify rows (single
 * active token — a re-issue invalidates the older link), inserts the new
 * hashed token with the policy TTL, then sends the verification email
 * SYNCHRONOUSLY through the kernel EmailSenderInterface seam (security
 * email: the raw token exists only inside the sent message — see the
 * contract docblock for why the outbox is deliberately bypassed).
 *
 * Transport failures NEVER propagate: the token row is still issued, the
 * outcome is logged, and the method returns false (the caller decides the
 * flash wording; the user can hit resend at any time).
 *
 * AUTH-005: 'identity.email_verification_requested' is audited AFTER the
 * send attempt — context carries NO token material, raw or hashed.
 *
 * @covers PRD AUTH-002 AUTH-005
 */
final class RequestEmailVerification
{
    public function __construct(
        private readonly ShieldUserRepository $users,
        private readonly UserProfileRepositoryInterface $profiles,
        private readonly IdentityTokenRepositoryInterface $tokens,
        private readonly EmailSenderInterface $email,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return bool TRUE when the verification email was accepted by the
     *             transport; FALSE when skipped (already verified), the
     *             user is unknown, or the transport failed
     */
    public function handle(int $userId): bool
    {
        $profile = $this->profiles->findByUserId($userId);

        if ($profile !== null && $profile->emailVerifiedAt !== null) {
            return false; // idempotent: already verified
        }

        $email = $this->users->emailOf($userId);

        if ($email === null) {
            log_message('error', '[identity] verification requested for unknown user #{id}.', ['id' => $userId]);

            return false;
        }

        // Single active token: a re-issue supersedes any pending link.
        $this->tokens->deletePending($userId, IdentityTokenPolicy::PURPOSE_EMAIL_VERIFY);

        $rawToken = IdentityTokenPolicy::generateRawToken();

        $token              = new IdentityToken();
        $token->userId      = $userId;
        $token->purpose     = IdentityTokenPolicy::PURPOSE_EMAIL_VERIFY;
        $token->tokenHash   = IdentityTokenPolicy::hashOf($rawToken);
        $token->expiresAt   = $this->clock->now()
            ->modify(sprintf('+%d seconds', IdentityTokenPolicy::ttlFor(IdentityTokenPolicy::PURPOSE_EMAIL_VERIFY)))
            ->format('Y-m-d H:i:s');
        $token->consumedAt  = null;

        try {
            // PM-RIDER-03 (PM5 §2.4, S1): the pending anchor's collision —
            // a concurrent re-issue landed its pending row first; the loser
            // answers the typed refusal and the surface keeps its own
            // outcome (the winner's email went out; never a 500).
            $this->tokens->add($token);
        } catch (IdentityTokenAlreadyPending $concurrent) {
            log_message('warning', '[identity] concurrent verification issue for user #{id}: the winner\'s link is live', [
                'id' => $userId,
            ]);

            return true;
        }

        $sent = false;

        try {
            $sent = $this->email->send($email, $this->subject(), $this->body($rawToken));
        } catch (Throwable $failure) {
            log_message('error', '[identity] verification email transport failed for user #{id}: {msg}', [
                'id'  => $userId,
                'msg' => $failure->getMessage(),
            ]);
        }

        // AUTH-005: sensitive-account event, no secrets in the context.
        $this->audit->record('identity.email_verification_requested', 'user', $userId, [
            'delivered' => $sent,
        ]);

        return $sent;
    }

    private function subject(): string
    {
        return 'Verify your email address';
    }

    /**
     * DEC-013-neutral factual copy: link + policy facts only, no invented
     * business wording.
     */
    private function body(string $rawToken): string
    {
        $url = site_url('auth/verify?token=' . $rawToken);

        return sprintf(
            '<p>A verification link was requested for your account email address.</p>'
            . '<p><a href="%s">Verify email address</a></p>'
            . '<p>The link expires in %s and can be used only once. '
            . 'If you did not create an account, ignore this message.</p>',
            esc($url),
            esc(IdentityTokenPolicy::ttlLabel(IdentityTokenPolicy::PURPOSE_EMAIL_VERIFY)),
        );
    }
}
