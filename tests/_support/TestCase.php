<?php

declare(strict_types=1);

namespace Tests\Support;

use CodeIgniter\Test\CIUnitTestCase;

/**
 * Base test case for all FontMarket tests (unit lane default).
 *
 * Feature/integration tests extend this and use CI4's testing traits.
 * Test DB access uses the `tests` SQLite in-memory group declared in
 * Config\Database::$tests.
 */
abstract class TestCase extends CIUnitTestCase
{
    /**
     * DISABLE the framework's per-test schema refresh default.
     *
     * CIUnitTestCase ships $refresh = true, and DatabaseTestTrait's
     * regressDatabase() then calls regress(0) on EVERY setUp — which wipes
     * the ENTIRE shared schema (MigrationRunner::regress() nulls the
     * namespace, so it reverts ALL modules' migrations, not just the class
     * namespace), then re-migrates only the class's own namespace. On the
     * shared-file test database that destroys the once-migration state for
     * every later test (the "table already exists" cascade of the
     * 2026-12-19 CI audit). Tests that genuinely need per-test isolation
     * clean their own table rows in setUp instead.
     */
    protected $refresh = false;

    private static bool $schemaReady = false;

    /** @var list<string> FM_DEBUG_MIGRATE table-diff tracker */
    private static array $debugTables = [];

    protected function setUp(): void
    {
        // Migrate the shared test database ONCE per phpunit process, BEFORE
        // parent::setUp(): DatabaseTestTrait::setUpDatabase() runs inside it
        // and would otherwise try to re-run migrations whose tables the
        // _support staging helpers had already created DIRECTLY (untracked
        // in db_migrations) — the "table already exists" collision.
        if (! self::$schemaReady) {
            self::$schemaReady = true;
            self::migrateSharedSchema();
        } else {
            // Insurance for any lane that re-created the Shield users table
            // after a wipe: the staging email column must exist for every test.
            self::ensureUsersEmailColumn();
        }

        parent::setUp();

        // Deterministic clock injection seam for domain services under test.
        \Config\Services::clock(false);
    }

    protected function tearDown(): void
    {
        // Per-test ROW isolation (the semantic equivalent of the old
        // refresh=true, minus the table-drop chaos): every module table is
        // cleared FK-safe after each test; the next test re-stages its own
        // fixtures. Tables themselves are never touched.
        \Tests\Support\Table::truncateMaster();

        if (getenv('FM_DEBUG_MIGRATE')) {
            $now = array_column(
                db()->query("SELECT name FROM sqlite_master WHERE type = 'table'")->getResultArray(),
                'name',
            );
            $gone = array_diff(self::$debugTables, $now);
            $newT = array_diff($now, self::$debugTables);
            if ($gone !== [] || $newT !== []) {
                fwrite(STDERR, sprintf(
                    "\n## TABLES CHANGED in %s::%s: gone[%s] new[%s]\n",
                    static::class,
                    $this->name(),
                    implode(',', $gone),
                    implode(',', $newT),
                ));
            }
            self::$debugTables = $now;
        }

        parent::tearDown();

        \Common\Log\CorrelationId::clear();
    }

    /**
     * Runs every namespace's migrations (framework packages + all FontMarket
     * modules) through the runner on the shared tests connection, so every
     * table creation is RECORDED in db_migrations. Mirrors
     * DatabaseTestTrait::migrateDatabase() (setNamespace(null) + latest).
     */
    private static function migrateSharedSchema(): void
    {
        $config = new \Config\Migrations();
        $config->enabled = true;

        $runner = \Config\Services::migrations($config, db(), false);
        $runner->setSilent(false);
        $runner->setNamespace(null)->latest('tests');

        if (getenv('FM_DEBUG_MIGRATE')) {
            $ns = array_keys(service('autoloader')->getNamespace());
            fwrite(STDERR, "\n## once-migration namespaces: " . implode(' | ', $ns) . "\n");
            $rows = db()->table('migrations')->select('namespace')->get()->getResultArray();
            fwrite(STDERR, '## history after: ' . count($rows) . " rows\n");
        }

        self::ensureUsersEmailColumn();
    }

    /**
     * The staging fixtures (CheckoutTestDatabase::user(), CatalogTestDatabase
     * ::stage(), inline feature-test stand-ins) write `users.email`, but the
     * real Shield users table has no email column (identities own emails).
     * RegisterLoginFlowTest + auth()->login() need the REAL Shield schema, so
     * the stand-in approach cannot replace it — instead, add a nullable email
     * column on top of the real table: Shield inserts leave it null, staging
     * fixtures fill it.
     */
    private static function ensureUsersEmailColumn(): void
    {
        // No-op when the users table itself is absent (a PRAGMA against a
        // missing table returns ZERO rows, so the column check below would
        // otherwise "pass" and the ALTER would explode with
        // "no such table: db_users").
        if (! \Tests\Support\Table::exists('users')) {
            return;
        }

        $db   = db();
        $cols = array_column(
            $db->query('PRAGMA table_info(' . $db->protectIdentifiers($db->DBPrefix . 'users') . ')')->getResultArray(),
            'name',
        );

        if (! in_array('email', $cols, true)) {
            \Config\Database::forge()->addColumn('users', [
                'email' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            ]);
        }
    }

    /** Convenience: build an ActorContext for tests. */
    protected function actorContext(
        ?int $userId = 1,
        array $groups = ['buyer'],
        array $permissions = [],
        string $correlationId = 'req_test',
    ): \Common\Authorization\ActorContext {
        return new \Common\Authorization\ActorContext(
            $userId,
            'test-user@example.test',
            $groups,
            $permissions,
            $correlationId,
        );
    }
}
