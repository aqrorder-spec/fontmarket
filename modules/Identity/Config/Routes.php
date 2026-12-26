<?php

declare(strict_types=1);

/**
 * Identity module routes — plain file required by app/Config/Routes.php
 * (explicit module wiring; PRD §11.2 group contract, lowercase-dashed
 * route names). PRD §11.2 note: route names there are contract examples,
 * not final — this file is the final Identity surface.
 */

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// --------------------------------------------------------------------
// Guest-only auth surface (Shield `noauth` filter redirects signed-in
// users away — PRD §6.1).
// --------------------------------------------------------------------
$routes->group('auth', ['filter' => 'noauth'], static function (RouteCollection $routes): void {
    $routes->get('register', '\Modules\Identity\Presentation\Auth\RegisterController::show', ['as' => 'auth-register']);
    // Rate limit per PRD §14.1 (session-13 security harness): 10 attempts / 60 s
    $routes->post('register', '\Modules\Identity\Presentation\Auth\RegisterController::attempt', ['as' => 'auth-register-action', 'filter' => 'ratelimit:10,60']);

    $routes->get('login', '\Modules\Identity\Presentation\Auth\LoginController::show', ['as' => 'auth-login']);
    // Rate limit per PRD §14.1 (session-13 security harness): 10 attempts / 60 s
    $routes->post('login', '\Modules\Identity\Presentation\Auth\LoginController::attempt', ['as' => 'auth-login-action', 'filter' => 'ratelimit:10,60']);

    $routes->get('forgot', '\Modules\Identity\Presentation\Auth\ForgotPasswordController::show', ['as' => 'auth-forgot']);
    // Rate limit per PRD §14.1 (session-13 security harness): 10 attempts / 60 s
    $routes->post('forgot', '\Modules\Identity\Presentation\Auth\ForgotPasswordController::attempt', ['as' => 'auth-forgot-action', 'filter' => 'ratelimit:10,60']);

    $routes->get('reset', '\Modules\Identity\Presentation\Auth\ResetPasswordController::show', ['as' => 'auth-reset']);
    // Rate limit per PRD §14.1 (session-13 security harness): 10 attempts / 60 s
    $routes->post('reset', '\Modules\Identity\Presentation\Auth\ResetPasswordController::attempt', ['as' => 'auth-reset-action', 'filter' => 'ratelimit:10,60']);
});

// --------------------------------------------------------------------
// AUTH-002: one-time hashed-token verification (link delivered by email).
// Deliberately OUTSIDE the noauth group: an emailed verification link must
// be confirmable in ANY session state (guest or signed-in) — the token is
// the credential here, not the session.
//
// FM-ST-04 (storefront re-audit 2026-12-26): the GET renders the
// confirmation page with ZERO state change (an email gateway's prefetch
// must never burn the single-use token); only the deliberate,
// CSRF-protected POST consumes it — rate limited per PRD §14.1 like the
// other auth action surfaces (10 / 60 s).
// --------------------------------------------------------------------
$routes->get('auth/verify', '\Modules\Identity\Presentation\Auth\VerifyEmailController::confirm', ['as' => 'auth-verify']);
$routes->post('auth/verify', '\Modules\Identity\Presentation\Auth\VerifyEmailController::verify', ['as' => 'auth-verify-action', 'filter' => 'ratelimit:10,60']);

// --------------------------------------------------------------------
// Layout back-compat alias: app/Views/layouts/public.php links `/login`
// for the sign-in entry; 302 to the canonical auth route above.
// --------------------------------------------------------------------
$routes->get(
    'login',
    static fn (): \CodeIgniter\HTTP\RedirectResponse => redirect()->to('/auth/login'),
    ['as' => 'login'],
);

// --------------------------------------------------------------------
// Session-authed surface (AUTH-004: server-side gate on sensitive area).
// --------------------------------------------------------------------
$routes->post('logout', '\Modules\Identity\Presentation\Auth\LogoutController::handle', ['as' => 'auth-logout', 'filter' => 'session']);

$routes->group('account', ['filter' => 'session'], static function (RouteCollection $routes): void {
    $routes->get('', '\Modules\Identity\Presentation\Account\ProfileController::show', ['as' => 'account-profile']);
    $routes->post('', '\Modules\Identity\Presentation\Account\ProfileController::update', ['as' => 'account-profile-update']);

    // AUTH-002: self-service verification-email resend (session-owned
    // recipient — the actor id never comes from input). Rate limited per
    // PRD §14.1 "sensitive actions" (session-13 security harness): 10 / 60 s.
    $routes->post('verify', '\Modules\Identity\Presentation\Account\ResendVerificationController::resend', ['as' => 'account-verify-resend', 'filter' => 'ratelimit:10,60']);
});
