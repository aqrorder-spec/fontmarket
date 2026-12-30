<?php

declare(strict_types=1);

/**
 * Isolated application for the Agent Browser smoke (WO §8): the router of
 * PHP's built-in server.
 *
 *   SMOKE_DB_HOST=127.0.0.1 SMOKE_DB_PORT=3307 SMOKE_DB_NAME=fontmarket_browser \
 *   php -S 127.0.0.1:8089 -t public scripts/browser-agent/router.php
 *
 * Every request receives the smoke database through $_ENV BEFORE the front
 * controller boots. A dotted process-env variable cannot do this job: PHP
 * drops environment names that are not identifiers, and the repository's
 * own .env fills $_ENV first anyway (BaseConfig::getEnvValue reads $_ENV
 * before getenv). The developer's .env is never touched. Static files fall
 * through to the server itself. Never serve this under ENVIRONMENT=testing:
 * CodeIgniter's Database\Config then swaps in the `tests` group (SQLite)
 * whatever database.default.* says.
 *
 * The database name must declare itself a test database: this application
 * is served with seeded fictional data and the development error handler.
 */

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if ($path !== '/' && is_file(dirname(__DIR__, 2) . '/public' . $path)) {
    return false;
}

$name = (string) (getenv('SMOKE_DB_NAME') ?: '');

if ($name === '' || preg_match('/\A(?:fontmarket_)?(?:ci|e2e|test|browser)[a-z0-9_]*\z/', $name) !== 1) {
    http_response_code(500);
    header('Content-Type: text/plain');
    echo "browser-agent router: SMOKE_DB_NAME must name a test database (got '{$name}')";

    return;
}

$_ENV['database.default.hostname'] = (string) (getenv('SMOKE_DB_HOST') ?: '127.0.0.1');
$_ENV['database.default.port']     = (string) (getenv('SMOKE_DB_PORT') ?: '3306');
$_ENV['database.default.database'] = $name;
$_ENV['database.default.username'] = (string) (getenv('SMOKE_DB_USER') ?: 'root');
$_ENV['database.default.password'] = (string) getenv('SMOKE_DB_PASS');
$_ENV['database.default.DBDriver']   = (string) (getenv('SMOKE_DB_DRIVER') ?: 'MySQLi');
$_ENV['CI_ENVIRONMENT']            = (string) (getenv('SMOKE_CI_ENV') ?: 'development');

// The application builds every redirect and route URL from Config\App's
// baseURL — its default (http://localhost:8080/, with index.php) would send
// the browser to a host that is not this one. Clean URLs: the router script
// itself is the rewrite.
$_ENV['app.baseURL']               = rtrim((string) (getenv('SMOKE_BASE_URL') ?: 'http://127.0.0.1:8089/'), '/') . '/';
$_ENV['app.indexPage']             = '';

require dirname(__DIR__, 2) . '/public/index.php';
