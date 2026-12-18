<?php

declare(strict_types=1);

namespace Config;

use CodeIgniter\Shield\Config\Auth as ShieldAuth;

/**
 * Shield authentication configuration (ADR-0005; PRD §6.1).
 *
 * Only presentation + redirect overrides; engine defaults inherited from the
 * package (session guard, bcrypt, password hashing, remember-me optional).
 * Auth views live centrally under app/Views (ADR-0013) and are authored by
 * the Identity module branch.
 */
class Auth extends ShieldAuth
{
    public array $views = [
        'login'           => 'account/auth/login',
        'register'        => 'account/auth/register',
        'forgotPassword'  => 'account/auth/forgot_password',
        'resetPassword'   => 'account/auth/reset_password',
        'email2fa'        => 'account/auth/email_2fa',
        'emailActivate'   => 'account/auth/email_activate',
    ];

    public array $redirects = [
        'register' => '/account',
        'login'    => '/account',
        'logout'   => '/',
    ];

    /**
     * Session hardening (PRD AUTH-003).
     */
    public array $sessionConfig = [
        'field'              => 'user',
        'allowRemembering'   => true,
        'rememberCookieName' => 'remember',
        'rememberLength'     => 30 * DAY,
        'absoluteTimeout'    => 7200,
        'idleTimeout'        => 1800,
        'timeToUpdate'       => 300,
    ];

    /**
     * Registration rules: allow listing only (PRD §14.1 L3 mass-assignment guard).
     */
    public array $userDatabaseFields = [
        'username', 'status',
    ];
}
