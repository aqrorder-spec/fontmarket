<?php

declare(strict_types=1);

/**
 * PHPUnit bootstrap (replaces the stock framework Test/bootstrap.php).
 *
 * The tests lane (Config\Database::$tests) is a FILE-backed SQLite database
 * (writable/test-db.sqlite) so the 'default'-group alias and the 'tests'
 * group share one physical database. A file would leak rows BETWEEN
 * phpunit runs (fixtures are idempotent, but count-based assertions are
 * not), so delete it up-front for a deterministic run.
 */

$testDb = dirname(__DIR__) . '/writable/test-db.sqlite';
if (is_file($testDb)) {
    @unlink($testDb);
}

require dirname(__DIR__) . '/vendor/codeigniter4/framework/system/Test/bootstrap.php';
