<?php

declare(strict_types=1);

namespace Modules\Identity\Presentation\Auth;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\RedirectResponse;
use Common\Log\CorrelationId;
use Modules\Identity\Config\Services;

/**
 * Login surface (PRD AUTH-001/AUTH-003).
 *
 * One GENERIC error for every credential failure (unknown email, wrong
 * password, backend failure) — the response body is identical so nothing
 * leaks whether an account exists (AUTH-001 no user enumeration).
 *
 * AUTH-006 enforcement point (documented, not implemented): after a
 * successful credential check, ShieldUserRepository::attemptLogin is where
 * MfaPolicy::requiresFor(<actor groups>) must be consulted before the
 * authenticated session is promoted — see Domain\MfaPolicy (NEEDS_REVIEW).
 *
 * @covers PRD AUTH-001 AUTH-003 AUTH-005
 */
final class LoginController extends Controller
{
    /** @var array<string, string> */
    private const RULES = [
        'email'    => 'required|valid_email|max_length[254]',
        'password' => 'required|max_length[255]',
    ];

    private const GENERIC_ERROR = 'Invalid email or password.';

    /**
     * GET /auth/login — ViewModel only.
     */
    public function show(): string
    {
        return view('auth/login', $this->viewModel());
    }

    public function attempt(): RedirectResponse
    {
        if (! $this->validate(self::RULES)) {
            return redirect()->route('auth-login')->withInput();
        }

        $email    = (string) $this->request->getPost('email');
        $password = (string) $this->request->getPost('password');

        $authenticated = Services::shieldUserRepository()->attemptLogin($email, $password);

        if (! $authenticated) {
            // AUTH-005: login failure audited WITHOUT secrets — no password
            // material, no raw email; a coarse domain hash only.
            service('auditWriter')->record('identity.login_failed', 'user', null, [
                'email_domain_hash' => \Modules\Identity\Domain\Events\UserRegistered::hashEmailDomain($email),
                'correlation_id'    => CorrelationId::current(),
            ]);

            return redirect()->route('auth-login')
                ->withInput()
                ->with('error', self::GENERIC_ERROR);
        }

        return redirect()->route('account-profile');
    }

    /**
     * @return array<string, mixed> ViewModel (title + validation errors state)
     */
    private function viewModel(): array
    {
        return [
            'title'  => 'Sign in',
            'errors' => $this->validator !== null ? $this->validator->getErrors() : [],
        ];
    }
}
