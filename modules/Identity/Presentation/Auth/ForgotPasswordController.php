<?php

declare(strict_types=1);

namespace Modules\Identity\Presentation\Auth;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\RedirectResponse;
use Modules\Identity\Config\Services;

/**
 * Forgot-password surface (PRD AUTH-002 + AUTH-001).
 *
 * The response is IDENTICAL whether or not the email is registered — no
 * user enumeration. The command (Application\Commands\RequestPasswordReset) issues the
 * expiring, hashed, single-use token and delivers the link through the
 * kernel EmailSenderInterface seam; token material never reaches this
 * layer (AUTH-005 — no secrets in presentation state).
 *
 * @covers PRD AUTH-001 AUTH-002
 */
final class ForgotPasswordController extends Controller
{
    /** @var array<string, string> */
    private const RULES = [
        'email' => 'required|valid_email|max_length[254]',
    ];

    private const GENERIC_RESPONSE =
        'If that email address is registered, a password reset link has been sent.';

    /**
     * GET /auth/forgot — ViewModel only.
     */
    public function show(): string
    {
        return view('auth/forgot', [
            'title'  => 'Reset your password',
            'errors' => $this->validator !== null ? $this->validator->getErrors() : [],
        ]);
    }

    public function attempt(): RedirectResponse
    {
        if (! $this->validate(self::RULES)) {
            return redirect()->route('auth-forgot')->withInput();
        }

        // Silent for unknown emails inside the command; the flash below is
        // generic either way (AUTH-001 — no user enumeration).
        Services::requestPasswordReset()->handle(
            (string) $this->request->getPost('email'),
        );

        return redirect()->route('auth-forgot')->with('message', self::GENERIC_RESPONSE);
    }
}
