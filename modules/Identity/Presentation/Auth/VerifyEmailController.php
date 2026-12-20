<?php

declare(strict_types=1);

namespace Modules\Identity\Presentation\Auth;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\RedirectResponse;
use Modules\Identity\Config\Services;

/**
 * Email-verification surface (PRD AUTH-002): GET /auth/verify?token=…
 * consumes the one-time hashed token (expiring, single-use — never stored
 * in plaintext; see Application\Commands\VerifyEmail for the policy gate).
 *
 * Token delivery arrived by EMAIL (the link in the verification message);
 * failures render the SAME generic message as the reset surface (AUTH-001
 * style: the response never reveals WHICH check failed — unknown, expired
 * and already-used tokens are indistinguishable).
 *
 * @covers PRD AUTH-001 AUTH-002
 */
final class VerifyEmailController extends Controller
{
    private const GENERIC_ERROR =
        'This verification link is invalid or has expired. Please request a new one.';

    public function verify(): RedirectResponse
    {
        $rawToken = (string) ($this->request->getGet('token') ?? '');

        if ($rawToken === '') {
            return $this->reject();
        }

        $verified = Services::verifyEmail()->handle($rawToken);

        if (! $verified) {
            return $this->reject();
        }

        return redirect()->route('auth-login')
            ->with('message', 'Your email address has been verified. You can sign in now.');
    }

    private function reject(): RedirectResponse
    {
        return redirect()->route('auth-login')
            ->with('error', self::GENERIC_ERROR);
    }
}
