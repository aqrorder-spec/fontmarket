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

    /**
     * Shared Shield login seam for feature lanes.
     *
     * The session service + the user info its handler carried SURVIVE across
     * tests (FeatureTestTrait restores the post-request $_SESSION snapshot),
     * so a second loginAs() in the SAME test — or a login in the NEXT test
     * after a session-destroy in setUp — would trip Shield's "already logged
     * in" guard on stale user info. Wipe the session user payload and drop
     * the cached authenticator first, then log in cleanly.
     */
    protected function loginShieldUser(\CodeIgniter\Shield\Entities\User $user): void
    {
        helper('auth'); // Shield's auth() helper

        $field = setting('Auth.sessionConfig')['field'] ?? 'user';
        session()->remove($field);

        $auth = service('auth');

        if ($auth instanceof \CodeIgniter\Shield\Auth) {
            $prop = new \ReflectionProperty($auth, 'authenticate');
            $authentication = $prop->getValue($auth);

            if ($authentication !== null) {
                (new \ReflectionProperty($authentication, 'instances'))->setValue($authentication, []);
            }
        }

        auth()->login($user);
    }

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

        // CI4 strict-mode transaction poison: handleTransStatus() flips
        // transStatus to false on ANY failed query while transDepth !== 0,
        // and in strict mode (default) neither transComplete() nor
        // transRollback() ever resets it. In production the poisoned process
        // dies at the request boundary; in phpunit one process spans the
        // whole suite, so a caught-and-expected UNIQUE violation in an early
        // test would silently roll back EVERY later transComplete() write
        // (the Cart "0 rows" / Finance "rolled back" cascade of the
        // 2026-12-19 audit). Reset the flag per test on BOTH shared
        // connection instances ('tests' + the aliased 'default').
        // CI4 strict-mode transaction poison (see resetTransStatus note
        // above) AND the silent-swallow trap: BaseConnection::query() does
        // NOT throw for failed statements inside a transaction unless
        // transException is enabled — unique/FK violations then land as
        // insertID=0 + a flagged transStatus, and the app's authored
        // try/catch contracts (unique-violation surfacing) never fire.
        // Enable exception semantics on both shared instances for every
        // test (the app repositories were authored against them).
        foreach (['tests', 'default'] as $group) {
            \Config\Database::connect($group)
                ->resetTransStatus()
                ->transException(true);
        }

        // The actorcontext filter injectMock()s the request-scoped
        // authorizer/actorContext per feature request; the LAST injected
        // instance survives into later unit tests in the same phpunit
        // process (a stale admin authorizer then denies nothing). Start
        // every test from the default (guest) resolution; feature requests
        // rebind via the filter and unit lanes inject their own actAs().
        \Config\Services::resetSingle('authorizer');
        \Config\Services::resetSingle('actorContext');

        // Shared-renderer data isolation (session-18): CI4's View persists
        // its data across render() calls while Config\View::$saveData is
        // true (view() merges: keys absent from the fresh payload retain
        // their SAVED values), and FeatureTestTrait resets
        // request/filters/validation per simulated request but NOT the
        // renderer. A branch flag set by one lane's render — e.g. this
        // project's library index notFound=true from the 404 detail/receipt
        // lanes — therefore SURVIVED into every later render of the same
        // view in this phpunit process, replacing a real listing with the
        // not-found branch (observed as the Security-suite re-execution of
        // LibraryAccessTest failing once `vendor/bin/phpunit` ran both
        // testsuites in one process; CI masked it by running the suites as
        // separate invocations). Reset the shared renderer per test — the
        // same instance-reset pattern as authorizer/actorContext above;
        // production is unaffected (every HTTP request boots a fresh
        // renderer; no long-lived worker renders views).
        \Config\Services::resetSingle('renderer');

        // Response isolation (S3-M14 exposure, the same shared-instance
        // class as the renderer note above): CI4's FeatureTestTrait runs
        // each simulated request through the SHARED response service, and
        // its headers SURVIVE into later lanes in the same phpunit process
        // — e.g. the preview route's immutable Cache-Control from a
        // successful serve() leaked onto a later lane's fail-closed 404
        // answer. Every test starts from a fresh response instance;
        // production is unaffected (every HTTP request boots its own
        // response).
        \Config\Services::resetSingle('response');

        // Rate-limit isolation (session-13 security harness): every test
        // starts with CLEAN throttle buckets. The throttler + its (Mock)
        // cache are PROCESS-shared, so buckets would otherwise accumulate
        // ACROSS test classes and throttle legitimate later lanes (an
        // identity-flow run legitimately registers ~10 users through the
        // same ip+path key). Production semantics are untouched — this
        // only resets test-lane state, and only the throttler_* keys.
        \Config\Services::resetSingle('throttler');
        $testCache = service('cache');
        if ($testCache instanceof \CodeIgniter\Test\Mock\MockCache) {
            $throttleKeys = new \ReflectionProperty($testCache, 'cache');
            foreach (array_keys($throttleKeys->getValue($testCache)) as $rawKey) {
                if (\is_string($rawKey) && \str_starts_with($rawKey, 'throttler_')) {
                    $testCache->delete($rawKey);
                }
            }
        }

        // Deterministic clock injection seam for domain services under test.
        \Config\Services::clock(false);

        // Shield's session authenticator memoizes userState (STATE_LOGGED_IN)
        // inside the process-shared Authentication instance cache: once any
        // test logs a user in, every LATER guest request in the same phpunit
        // process short-circuits loggedIn()===true (feature lanes then see
        // "Response is not a redirect" instead of the login redirect). Drop
        // the cached authenticator instances so the next request rebuilds
        // one from the (blanked) session. The users table itself is never
        // touched — see truncateMaster().
        if (\class_exists(\CodeIgniter\Shield\Auth::class)) {
            $auth = service('auth');

            if ($auth instanceof \CodeIgniter\Shield\Auth) {
                $prop = new \ReflectionProperty($auth, 'authenticate');
                $authentication = $prop->getValue($auth);

                if ($authentication !== null) {
                    (new \ReflectionProperty($authentication, 'instances'))->setValue($authentication, []);
                }
            }

            // The session SERVICE also survives between tests (the array
            // handler keeps its payload even after FeatureTestTrait blanks
            // the $_SESSION superglobal), so Shield's next login() would
            // refuse ("already logged in") and reads would see a STALE
            // user. Wipe the payload per test; flash data does not cross
            // feature-test requests anyway.
            try {
                session()->destroy();
            } catch (\Throwable $sessionUnavailable) {
                // Lanes without a booted session (pure unit tests) skip.
            }
        }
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
