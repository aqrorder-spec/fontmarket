<?php

declare(strict_types=1);

namespace Modules\Identity\Presentation\Auth;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\RedirectResponse;
use Modules\Identity\Config\Services;

/**
 * Email-verification surface (PRD AUTH-002; storefront re-audit 2026-12-26
 * FM-ST-04): GET /auth/verify?token=… renders the CONFIRMATION page with
 * ZERO state change — an emailed link may be prefetched or scanned by
 * email-security gateways WITHOUT consuming the one-time hashed token
 * (expiring, single-use, never stored in plaintext — see
 * Application\Commands\VerifyEmail for the policy gate). Only the
 * deliberate, CSRF-protected POST /auth/verify consumes it.
 *
 * The confirmation page never reveals token validity (AUTH-001 style): a
 * missing, unknown, expired or already-used token is indistinguishable
 * until the POST — which answers with the SAME generic message as the
 * reset surface.
 *
 * @covers PRD AUTH-001 AUTH-002
 */
final class VerifyEmailController extends Controller
{
    private const GENERIC_ERROR =
        'This verification link is invalid or has expired. Please request a new one.';

    /**
     * GET — ViewModel only: render the confirmation page. NO token
     * consumption, NO profile stamp, NO audit write (prefetch-safe).
     */
    public function confirm(): string
    {
        return view('auth/verify', [
            'title' => 'Verify your email address',
            'token' => (string) ($this->request->getGet('token') ?? ''),
        ]);
    }

    /**
     * POST — the deliberate confirmation: consume the one-time token.
     */
    public function verify(): RedirectResponse
    {
        $rawToken = (string) ($this->request->getPost('token') ?? '');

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
