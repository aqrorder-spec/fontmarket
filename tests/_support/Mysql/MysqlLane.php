<?php

declare(strict_types=1);

namespace Tests\Support\Mysql;

/**
 * MySQL 8.4 concurrency lane plumbing (session-19, F-10): the shared
 * helper used by BOTH the phpunit parent process and the standalone
 * child scripts (tests/mysql-concurrency/support/*.php — they load the
 * composer autoloader, so this class resolves there too).
 *
 * The lane is ENV-GATED: FONTMARKET_MYSQL_* (set by the dedicated CI
 * step against the mysql:8.4 service container). Without the env the
 * lane SKIPS — local SQLite runs never count as MySQL concurrency
 * evidence (the repair pack's explicit rule).
 */
final class MysqlLane
{
    /** @return array{host: string, port: string, database: string, username: string, password: string} */
    public static function env(): array
    {
        return [
            'host'     => (string) (getenv('FONTMARKET_MYSQL_HOST') ?: '127.0.0.1'),
            'port'     => (string) (getenv('FONTMARKET_MYSQL_PORT') ?: '3306'),
            'database' => (string) (getenv('FONTMARKET_MYSQL_DB') ?: 'fontmarket_ci'),
            'username' => (string) (getenv('FONTMARKET_MYSQL_USER') ?: 'root'),
            'password' => (string) (getenv('FONTMARKET_MYSQL_PASSWORD') ?: ''),
        ];
    }

    public static function envPresent(): bool
    {
        return getenv('FONTMARKET_MYSQL_HOST') !== false
            && getenv('FONTMARKET_MYSQL_DB') !== false;
    }

    /**
     * MySQLi connection settings for the CI service (utf8mb4 + strict,
     * mirroring the production default group posture).
     *
     * @return array<string, mixed>
     */
    public static function group(): array
    {
        $env = self::env();

        return [
            'DSN'          => '',
            'hostname'     => $env['host'],
            'username'     => $env['username'],
            'password'     => $env['password'],
            'database'     => $env['database'],
            'DBDriver'     => 'MySQLi',
            'DBPrefix'     => '',
            'pConnect'     => false,
            'DBDebug'      => true,
            'charset'      => 'utf8mb4',
            'DBCollat'     => 'utf8mb4_unicode_ci',
            'swapPre'      => '',
            'encrypt'      => false,
            'compress'     => false,
            'strictOn'     => true,
            'failover'     => [],
            'port'         => (int) $env['port'],
            'numberNative' => false,
            'foundRows'    => false,
        ];
    }

    /**
     * Repoint the loaded Config\Database instance's 'tests' AND 'default'
     * groups at the MySQL service, then purge the cached shared connection
     * instances so the next db_connect() builds from the repointed
     * settings. Call BEFORE any database use in the process.
     *
     * NOTE: config('Database') resolves the app's Config\Database instance
     * (the config() helper takes the SHORT name — passing a framework FQCN
     * resolves the wrong class, the exact first-run CI failure).
     */
    public static function repoint(): void
    {
        $dbConfig = config('Database');
        $mysql    = self::group();

        $dbConfig->tests   = $mysql;
        $dbConfig->default = $mysql;

        $instances = new \ReflectionProperty(\Config\Database::class, 'instances');
        $instances->setAccessible(true);

        $map = $instances->getValue();

        if (is_array($map)) {
            unset($map['tests'], $map['default']);
            $instances->setValue(null, $map);
        }
    }

    /** @return array<string, string> curated child-process environment */
    public static function childEnv(): array
    {
        $env = [
            'CI_ENVIRONMENT'         => 'development',
            'FONTMARKET_MYSQL_HOST'  => self::env()['host'],
            'FONTMARKET_MYSQL_PORT'  => self::env()['port'],
            'FONTMARKET_MYSQL_DB'    => self::env()['database'],
            'FONTMARKET_MYSQL_USER'  => self::env()['username'],
            'FONTMARKET_MYSQL_PASSWORD' => self::env()['password'],
            'PATH'                   => (string) getenv('PATH'),
        ];

        // A user-space PHP (no system php.ini) boots its children — PHP_BINARY
        // is the RAW binary, run without -c — extension-less unless the
        // parent's ini + library path ride along (no-ops on a stock install).
        foreach (['HOME', 'PHPRC', 'LD_LIBRARY_PATH'] as $passthrough) {
            if (($value = getenv($passthrough)) !== false) {
                $env[$passthrough] = $value;
            }
        }

        return $env;
    }
}
