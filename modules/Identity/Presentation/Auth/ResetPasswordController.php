<?php

declare(strict_types=1);

namespace Modules\Identity\Presentation\Auth;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\RedirectResponse;
use Modules\Identity\Config\Services;

/**
 * Reset-password surface (PRD AUTH-002: expiring token, single use per
 * policy, never stored in plaintext — the identity_tokens mechanism
 * behind Application\Commands\ResetPassword).
 *
 * The form carries the email + token (from the emailed reset link —
 * delivery via the kernel emailSender seam); failures render the SAME generic
 * message (AUTH-001: the response does not reveal whether the email or
 * token maps to an account).
 *
 * @covers PRD AUTH-001 AUTH-002
 */
final class ResetPasswordController extends Controller
{
    /** @var array<string, string> */
    private const RULES = [
        'token'            => 'required|max_length[255]',
        'email'            => 'required|valid_email|max_length[254]',
        'password'         => 'required|min_length[10]|max_length[255]',
        'password_confirm' => 'required|matches[password]',
    ];

    private const GENERIC_ERROR =
        'This password reset link is invalid or has expired. Please request a new one.';

    /**
     * GET /auth/reset?token=…&email=… — ViewModel only.
     */
    public function show(): string
    {
        return view('auth/reset', [
            'title'  => 'Choose a new password',
            'token'  => (string) ($this->request->getGet('token') ?? ''),
            'email'  => (string) ($this->request->getGet('email') ?? ''),
            'errors' => $this->validator !== null ? $this->validator->getErrors() : [],
        ]);
    }

    public function attempt(): RedirectResponse
    {
        if (! $this->validate(self::RULES)) {
            return redirect()->route('auth-reset')->withInput();
        }

        $changed = Services::resetPassword()->handle(
            (string) $this->request->getPost('email'),
            (string) $this->request->getPost('token'),
            (string) $this->request->getPost('password'),
        );

        if (! $changed) {
            return redirect()->route('auth-reset')
                ->withInput()
                ->with('error', self::GENERIC_ERROR);
        }

        return redirect()->route('auth-login')
            ->with('message', 'Your password has been changed. You can sign in now.');
    }
}
