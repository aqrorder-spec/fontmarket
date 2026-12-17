<?php

declare(strict_types=1);

namespace Modules\Creator\Infrastructure;

use CodeIgniter\Database\MigrationRunner;
use Config\Database;
use Config\Migrations;

/**
 * Module database provider (test/dev seam).
 *
 * Production schema management is `php spark migrate --all` (README quick
 * start; PLAN.md §3 fixed filename ordering). This provider exists so the
 * test lanes can stage ONLY the Creator migration set without depending
 * on other modules' branches being merged.
 *
 * @covers CRT-001 CRT-002 CRT-003 CRT-004 CRT-005
 */
final class DatabaseProvider
{
    public const MIGRATION_NAMESPACE = 'Modules\Creator';

    /**
     * Run the Creator module migrations (filename order) on the default
     * connection (tests group under ENVIRONMENT=testing). Idempotent:
     * already-run versions are skipped by the runner.
     */
    public static function migrate(): void
    {
        $runner = self::runner();
        $runner->setNamespace(self::MIGRATION_NAMESPACE);
        $runner->latest('tests');
    }

    /**
     * Roll the Creator module migrations back to version 0 (test cleanup).
     */
    public static function regress(): void
    {
        $runner = self::runner();
        $runner->setNamespace(self::MIGRATION_NAMESPACE);
        $runner->regress(0, 'tests');
    }

    private static function runner(): MigrationRunner
    {
        $config          = new Migrations();
        $config->enabled = true;

        /** @var MigrationRunner $runner */
        $runner = service('migrations', $config, Database::connect(), false);

        return $runner;
    }
}
