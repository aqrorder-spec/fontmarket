<?php

declare(strict_types=1);

/**
 * Isolated spark console for the Agent Browser smoke (WO §8): runs ONE
 * framework command against the smoke database, without touching the
 * repository's .env (the router.php notes explain why an environment
 * variable cannot select the database).
 *
 *   SMOKE_DB_HOST=127.0.0.1 SMOKE_DB_PORT=3307 SMOKE_DB_NAME=fontmarket_browser \
 *   php scripts/browser-agent/console.php migrate --all
 *   php scripts/browser-agent/console.php outbox:process 5
 *
 * Arguments are passed exactly as spark passes them: the framework's own
 * command-line parser supplies the command's parameters (positional words
 * with integer keys, flags through CLI::getOption()).
 */

$repoRoot = dirname(__DIR__, 2);
$database = (string) (getenv('SMOKE_DB_NAME') ?: '');
$command  = $argv[1] ?? '';

if ($command === '' || $database === '' || preg_match('/\A(?:fontmarket_)?(?:ci|e2e|test|browser)[a-z0-9_]*\z/', $database) !== 1) {
    fwrite(STDERR, "usage: SMOKE_DB_NAME=<test database> php console.php <command> [flags...]\n");

    exit(2);
}

error_reporting(E_ALL);
ini_set('display_errors', '1');

define('FCPATH', $repoRoot . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR);
chdir($repoRoot);

require $repoRoot . '/app/Config/Paths.php';
$paths = new \Config\Paths();
require $paths->systemDirectory . '/Boot.php';
require $repoRoot . '/vendor/autoload.php';

(new CodeIgniter\Config\DotEnv($repoRoot))->load();

if (! defined('ENVIRONMENT')) {
    define('ENVIRONMENT', $_ENV['CI_ENVIRONMENT'] ?? 'development');
}

\CodeIgniter\Boot::bootConsole($paths);

$dbConfig                 = config('Database');
$dbConfig->default['hostname'] = (string) (getenv('SMOKE_DB_HOST') ?: '127.0.0.1');
$dbConfig->default['port']      = (int) (getenv('SMOKE_DB_PORT') ?: 3306);
$dbConfig->default['database']  = $database;
$dbConfig->default['username']  = (string) (getenv('SMOKE_DB_USER') ?: 'root');
$dbConfig->default['password']  = (string) getenv('SMOKE_DB_PASS');

$instances = new ReflectionProperty(\Config\Database::class, 'instances');
$instances->setAccessible(true);
$instances->setValue(null, []);

// The same segments spark hands to Commands::run(): [0 => '5'] for
// `outbox:process 5`; flags (`--all`) are read by the command itself.
$params = array_slice(\CodeIgniter\CLI\CLI::getSegments(), 1);

$status = (new \CodeIgniter\CLI\Commands())->run($command, $params);

exit(is_int($status) ? $status : 0);
