<?php

declare(strict_types=1);

namespace Modules\Identity\Presentation\Auth;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\RedirectResponse;
use Modules\Identity\Config\Services;
use Throwable;

/**
 * Registration surface (PRD AUTH-001).
 *
 * Presentation-only responsibilities: rule-array validation (CI4 4.7 ships
 * the ValidationTrait behavior directly on the base Controller —
 * validate()/validateData()), ONE application-service call (RegisterUser),
 * ViewModel rendering. No SQL, no state logic, no Shield calls (all behind
 * the ShieldUserRepository seam).
 *
 * @covers PRD AUTH-001
 */
final class RegisterController extends Controller
{
    /**
     * Explicit rule array (allowlist — PRD §14.1 L3).
     *
     * Password floor is a conservative technical minimum (PRD is silent on
     * the exact policy; Shield's strong-password rule applies in addition
     * once the package is installed).
     *
     * @var array<string, string>
     */
    private const RULES = [
        'email'            => 'required|valid_email|max_length[254]',
        'username'         => 'required|min_length[3]|max_length[100]|alpha_dash',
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
            Services::registerUser()->handle(
                (string) $this->request->getPost('email'),
                (string) $this->request->getPost('username'),
                (string) $this->request->getPost('password'),
            );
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

        return redirect()->route('auth-login')
            ->with('message', 'Your account has been created. You can sign in now.');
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
