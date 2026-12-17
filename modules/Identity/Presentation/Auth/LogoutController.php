<?php

declare(strict_types=1);

namespace Modules\Identity\Presentation\Auth;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\RedirectResponse;
use Modules\Identity\Config\Services;

/**
 * POST /logout (filter `session`) — AUTH-003: logout invalidates the
 * session (Shield's logout), then redirects to the login page with a
 * neutral message. POST-only by CSRF-covered route (the public layout's
 * GET /logout link is a known layout gap — see module report).
 *
 * @covers PRD AUTH-003
 */
final class LogoutController extends Controller
{
    public function handle(): RedirectResponse
    {
        Services::shieldUserRepository()->logoutCurrentUser();

        return redirect()->route('auth-login')
            ->with('message', 'You have signed out.');
    }
}
