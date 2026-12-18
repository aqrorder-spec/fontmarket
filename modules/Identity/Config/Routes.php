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
    $routes->post('register', '\Modules\Identity\Presentation\Auth\RegisterController::attempt', ['as' => 'auth-register-action']);

    $routes->get('login', '\Modules\Identity\Presentation\Auth\LoginController::show', ['as' => 'auth-login']);
    $routes->post('login', '\Modules\Identity\Presentation\Auth\LoginController::attempt', ['as' => 'auth-login-action']);

    $routes->get('forgot', '\Modules\Identity\Presentation\Auth\ForgotPasswordController::show', ['as' => 'auth-forgot']);
    $routes->post('forgot', '\Modules\Identity\Presentation\Auth\ForgotPasswordController::attempt', ['as' => 'auth-forgot-action']);

    $routes->get('reset', '\Modules\Identity\Presentation\Auth\ResetPasswordController::show', ['as' => 'auth-reset']);
    $routes->post('reset', '\Modules\Identity\Presentation\Auth\ResetPasswordController::attempt', ['as' => 'auth-reset-action']);
});

// --------------------------------------------------------------------
// Layout back-compat alias: app/Views/layouts/public.php links `/login`
// for the sign-in entry; 302 to the canonical auth route above.
// --------------------------------------------------------------------
$routes->get(
    'login',
    static fn (): \CodeIgniter\HTTP\RedirectResponse => redirect()->to('/auth/login'),
    ['as' => 'login-alias'],
);

// --------------------------------------------------------------------
// Session-authed surface (AUTH-004: server-side gate on sensitive area).
// --------------------------------------------------------------------
$routes->post('logout', '\Modules\Identity\Presentation\Auth\LogoutController::handle', ['as' => 'auth-logout', 'filter' => 'session']);

$routes->group('account', ['filter' => 'session'], static function (RouteCollection $routes): void {
    $routes->get('', '\Modules\Identity\Presentation\Account\ProfileController::show', ['as' => 'account-profile']);
    $routes->post('', '\Modules\Identity\Presentation\Account\ProfileController::update', ['as' => 'account-profile-update']);
});
