<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Contracts\EmailSenderInterface;
use Common\Time\Clock;
use Modules\Identity\Domain\Contracts\IdentityTokenRepositoryInterface;
use Modules\Identity\Domain\Entities\IdentityToken;
use Modules\Identity\Domain\Exceptions\IdentityTokenAlreadyPending;
use Modules\Identity\Domain\IdentityTokenPolicy;
use Modules\Identity\Infrastructure\ShieldUserRepository;

/**
 * Password-reset token request (PRD AUTH-002 + AUTH-001).
 *
 * SILENT for unknown emails: no row is written, no email is sent, and the
 * caller answers with the same generic flash either way (no user
 * enumeration). For a registered address: delete the user's pending
 * password_reset rows (single active link — a re-request supersedes the
 * older one), insert the new hashed token, deliver the reset link
 * synchronously through the kernel EmailSenderInterface seam (the raw
 * token exists only inside the sent message — see the contract docblock
 * for why the outbox is deliberately bypassed).
 *
 * AUTH-005: 'identity.password_reset_requested' audited for known users
 * only — context carries no secrets.
 *
 * @covers PRD AUTH-001 AUTH-002 AUTH-005
 */
final class RequestPasswordReset
{
    public function __construct(
        private readonly ShieldUserRepository $users,
        private readonly IdentityTokenRepositoryInterface $tokens,
        private readonly EmailSenderInterface $email,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    public function handle(string $email): void
    {
        $userId = $this->users->userIdByEmail($email);

        if ($userId === null) {
            return; // silent: no enumeration, no row, no email
        }

        // Single active link: a re-request invalidates the pending one.
        $this->tokens->deletePending($userId, IdentityTokenPolicy::PURPOSE_PASSWORD_RESET);

        $rawToken = IdentityTokenPolicy::generateRawToken();

        $token              = new IdentityToken();
        $token->userId      = $userId;
        $token->purpose     = IdentityTokenPolicy::PURPOSE_PASSWORD_RESET;
        $token->tokenHash   = IdentityTokenPolicy::hashOf($rawToken);
        $token->expiresAt   = $this->clock->now()
            ->modify(sprintf('+%d seconds', IdentityTokenPolicy::ttlFor(IdentityTokenPolicy::PURPOSE_PASSWORD_RESET)))
            ->format('Y-m-d H:i:s');
        $token->consumedAt  = null;

        try {
            // PM-RIDER-03 (PM5 §2.4, S1): the pending anchor's collision —
            // a concurrent request landed its pending row first; the loser
            // answers the typed refusal (both CI4 shapes, verified by the
            // repository's own re-read). The user-visible outcome stays
            // the surface's own generic one — the winner's email went out;
            // no enumeration change, never a 500.
            $this->tokens->add($token);
        } catch (IdentityTokenAlreadyPending $concurrent) {
            log_message('warning', '[identity] concurrent reset issue for user #{id}: the winner\'s link is live', [
                'id' => $userId,
            ]);

            return;
        }

        $sent = false;

        try {
            $sent = $this->email->send($email, 'Reset your password', $this->body($rawToken, $email));
        } catch (\Throwable $failure) {
            // Token row stays issued (the user may re-request); transport
            // failure is logged, never surfaced — the flash stays generic.
            log_message('error', '[identity] reset email transport failed for user #{id}: {msg}', [
                'id'  => $userId,
                'msg' => $failure->getMessage(),
            ]);
        }

        // AUTH-005 + FM-ST-10 (storefront re-audit 2026-12-26): the
        // sensitive-account event carries the transport OUTCOME — the
        // accepted-vs-rejected boolean is audited ('delivered'), mirroring
        // the RequestEmailVerification convention. The client-facing flash
        // stays generic either way (AUTH-001: no account enumeration).
        $this->audit->record('identity.password_reset_requested', 'user', $userId, [
            'delivered' => $sent,
        ]);
    }

    /**
     * DEC-013-neutral factual copy: link + policy facts only. The link
     * pre-fills the reset form's token + email fields.
     */
    private function body(string $rawToken, string $email): string
    {
        $url = site_url('auth/reset?token=' . $rawToken . '&email=' . rawurlencode($email));

        return sprintf(
            '<p>A password reset was requested for your account.</p>'
            . '<p><a href="%s">Choose a new password</a></p>'
            . '<p>The link expires in %s and can be used only once. '
            . 'If you did not request this, ignore this message.</p>',
            esc($url),
            esc(IdentityTokenPolicy::ttlLabel(IdentityTokenPolicy::PURPOSE_PASSWORD_RESET)),
        );
    }
}
