<?php

declare(strict_types=1);

namespace Modules\Identity\Presentation\Auth;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\RedirectResponse;
use Modules\Identity\Config\Services;
use Throwable;

/**
 * Registration surface (PRD AUTH-001; AUTH-002 verification trigger).
 *
 * Presentation-only responsibilities: rule-array validation (CI4 4.7 ships
 * the ValidationTrait behavior directly on the base Controller —
 * validate()/validateData()), ONE application-service call (RegisterUser)
 * plus the post-registration verification-email dispatch (AUTH-002),
 * ViewModel rendering. No SQL, no state logic, no Shield calls (all behind
 * the ShieldUserRepository seam).
 *
 * @covers PRD AUTH-001 AUTH-002
 */
final class RegisterController extends Controller
{
    /**
     * Explicit rule array (allowlist — PRD §14.1 L3).
     *
     * Password floor is a conservative technical minimum (PRD is silent
     * on the exact policy; the effective policy is exactly this rule set —
     * min_length[10]; Shield's strong-password rule has ZERO callers here,
     * PM-AUD-05 PM5-IDN-04 — the earlier "applies in addition" claim was
     * false and is corrected by this batch).
     *
     * PM5-IDN-04: username bound to Shield's `users.username varchar(30)`
     * (the vendor migration; LIVE DDL) — a 31..100-char username passed
     * validation and died on MySQL strict mode inside the registration
     * transaction; the bound is the column's.
     *
     * @var array<string, string>
     */
    private const RULES = [
        'email'            => 'required|valid_email|max_length[254]',
        'username'         => 'required|min_length[3]|max_length[30]|alpha_dash',
        'password'         => 'required|min_length[10]|max_length[255]',
        'password_confirm' => 'required|matches[password]',
    ];

    /**
     * GET /auth/register — ViewModel only (PRD §27.3: no queries in views).
     */
    public function show(): string
    {
        return view('auth/register', $this->viewModel());
    }

    /**
     * POST /auth/register — on success redirect to the login page.
     */
    public function attempt(): RedirectResponse
    {
        if (! $this->validate(self::RULES)) {
            return redirect()->route('auth-register')->withInput();
        }

        try {
            $userId = Services::registerUser()->handle(
                (string) $this->request->getPost('email'),
                (string) $this->request->getPost('username'),
                (string) $this->request->getPost('password'),
            );

            // AUTH-002: the verification email rides on registration (the
            // token row + delivery live inside the command; a transport
            // failure NEVER fails the registration — the flash wording
            // below stays generic either way).
            try {
                Services::requestEmailVerification()->handle($userId);
            } catch (Throwable $verificationFailure) {
                log_message('error', '[identity] post-registration verification dispatch failed: {msg}', [
                    'msg' => $verificationFailure->getMessage(),
                ]);
            }
        } catch (Throwable $failure) {
            // AUTH-001 (no user enumeration): one generic failure message —
            // never "email already registered", never internals.
            log_message('error', '[identity] registration failed: {msg}', [
                'msg' => $failure->getMessage(),
            ]);

            return redirect()->route('auth-register')
                ->withInput()
                ->with('error', 'Registration could not be completed. Please review your details and try again.');
        }

        return redirect()->route('auth-login')->with(
            'message',
            'Your account has been created. Check your email to verify your address, then sign in.',
        );
    }

    /**
     * @return array<string, mixed> ViewModel (title + validation errors state)
     */
    private function viewModel(): array
    {
        return [
            'title'  => 'Create your account',
            'errors' => $this->validator !== null ? $this->validator->getErrors() : [],
        ];
    }
}
