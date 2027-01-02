<?php

declare(strict_types=1);

namespace Tests\Support\Mysql;

use CodeIgniter\Test\CIUnitTestCase;
use RuntimeException;

/**
 * Base class for the MySQL 8.4 concurrency lane (session-19, F-10): an
 * env-gated phpunit lane that stages fixtures on the REAL MySQL schema
 * (CI's mysql:8.4 service, migrated earlier in the same job) and drives
 * INDEPENDENT child processes (one CI4 boot + one MySQL connection
 * each) through the REAL application commands.
 *
 * Without FONTMARKET_MYSQL_* the lane SKIPS: local SQLite runs are not
 * MySQL concurrency evidence and must stay green and honest.
 */
abstract class MysqlConcurrencyTestCase extends CIUnitTestCase
{
    /** Absolute path of the child worker script. */
    private const CHILD_SCRIPT = TESTPATH . 'mysql-concurrency/support/settle_child.php';

    /** Wall-clock ceiling per child process (CI4 boot + settle + holds). */
    private const CHILD_TIMEOUT_SECONDS = 60;

    private const MARKER_TIMEOUT_SECONDS = 15;

    protected function setUp(): void
    {
        if (! MysqlLane::envPresent()) {
            $this->markTestSkipped(
                'MySQL 8.4 concurrency lane unavailable (FONTMARKET_MYSQL_* not set) — '
                . 'this lane executes in CI against the mysql:8.4 service only; '
                . 'SQLite runs are not MySQL concurrency evidence (F-10).',
            );
        }

        parent::setUp();

        MysqlLane::repoint();
    }

    protected function tearDown(): void
    {
        if (MysqlLane::envPresent()) {
            $this->cleanConcurrencyTables();
        }

        parent::tearDown();
    }

    /**
     * The lane runs on MySQL/InnoDB only — the whole point of F-10 is
     * the InnoDB row-lock + unique-index behavior.
     */
    protected function assertDriverIsMysql(): void
    {
        $this->assertSame('MySQLi', db_connect()->DBDriver, 'The concurrency lane must run on the MySQLi driver.');
    }

    // ----------------------------------------------------------------
    // Child process plumbing (independent process = independent
    // connection; the settlement serialization is the ONLY thing that
    // orders them)
    // ----------------------------------------------------------------

    /**
     * @param array<string, mixed> $args
     *
     * @return resource{proc: resource, stdout: resource, stderr: resource}
     */
    protected function spawnChild(string $mode, array $args)
    {
        $json = json_encode($args, JSON_UNESCAPED_SLASHES);

        $cmdline = sprintf(
            '%s %s %s %s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(self::CHILD_SCRIPT),
            escapeshellarg($mode),
            escapeshellarg((string) $json),
        );

        $pipes = [];
        $proc  = proc_open($cmdline, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, MysqlLane::childEnv());

        $this->assertIsResource($proc, sprintf('Child worker "%s" spawned.', $mode));

        return ['proc' => $proc, 'stdout' => $pipes[1], 'stderr' => $pipes[2]];
    }

    /**
     * Await a child's exit and decode its JSON outcome line.
     *
     * When the child reports a failure, its stdout/stderr tails are
     * attached to the decoded payload so every later assertion message
     * carries the child's own error text (CI-visible diagnosis).
     *
     * @param resource{proc: resource, stdout: resource, stderr: resource} $child
     *
     * @return array<string, mixed>
     */
    protected function awaitChild(array $child, string $label): array
    {
        $deadline = time() + self::CHILD_TIMEOUT_SECONDS;

        do {
            $status = proc_get_status($child['proc']);
            $this->assertLessThan($deadline, time(), sprintf('%s exceeded the wall-clock ceiling.', $label));
            usleep(50_000);
        } while ($status['running']);

        $stdout = (string) stream_get_contents($child['stdout']);
        $stderr = (string) stream_get_contents($child['stderr']);
        proc_close($child['proc']);

        $lines = array_values(array_filter(array_map('trim', explode("\n", $stdout))));
        $last  = $lines === [] ? '' : $lines[count($lines) - 1];
        $this->assertNotSame('', $last, sprintf('%s produced no outcome line. stderr: %s', $label, substr($stderr, -400)));

        $decoded = json_decode($last, true);
        $this->assertIsArray($decoded, sprintf('%s outcome line is JSON. raw: %s', $label, substr($last, 0, 400)));

        /** @var array<string, mixed> $decoded */
        if (($decoded['ok'] ?? null) !== true) {
            $decoded['_stdout_tail'] = substr($stdout, -600);
            $decoded['_stderr_tail'] = substr($stderr, -600);
        }

        return $decoded;
    }

    /**
     * @param resource{proc: resource, stdout: resource, stderr: resource} $child
     * @param array<string, mixed> $child
     */
    protected function peekChildOutput(array $child): string
    {
        $peek = '';

        foreach (['stdout', 'stderr'] as $stream) {
            if (! is_resource($child[$stream])) {
                continue;
            }

            stream_set_blocking($child[$stream], false);
            $chunk = (string) stream_get_contents($child[$stream]);
            stream_set_blocking($child[$stream], true);

            if ($chunk !== '') {
                $peek .= sprintf("[%s] %s\n", $stream, substr($chunk, -600));
            }
        }

        return $peek === '' ? '(no output yet)' : $peek;
    }

    /**
     * Kill a child mid-flight (the interruption scenario): SIGTERM then
     * reap; MySQL rolls the open transaction back on connection death.
     *
     * @param resource{proc: resource, stdout: resource, stderr: resource} $child
     */
    protected function killChild(array $child, string $label): void
    {
        $running = proc_get_status($child['proc']);

        if (! $running['running']) {
            throw new RuntimeException(sprintf('%s already exited before the kill point.', $label));
        }

        proc_terminate($child['proc']);
        usleep(300_000);

        $deadline = time() + 10;

        while (proc_get_status($child['proc'])['running'] && time() < $deadline) {
            usleep(100_000);
        }

        proc_close($child['proc']);
    }

    /**
     * @param resource{proc: resource, stdout: resource, stderr: resource} $child
     * @param array<string, mixed> $child
     */
    protected function awaitMarker(string $path, string $what, array $child = []): void
    {
        $deadline = time() + self::MARKER_TIMEOUT_SECONDS;

        while (! is_file($path)) {
            if (time() >= $deadline) {
                $peek = $child !== [] ? $this->peekChildOutput($child) : '(no child reference)';
                $status = $child !== [] ? proc_get_status($child['proc']) : [];
                $this->fail(sprintf(
                    "Timed out waiting for the %s marker (child running=%s). Child output so far:\n%s",
                    $what,
                    $status['running'] ?? 'n/a',
                    $peek,
                ));
            }

            clearstatcache();
            usleep(50_000);
        }
    }

    protected function marker(string $name): string
    {
        return sys_get_temp_dir() . '/fm-conc-' . $name . '-' . uniqid('', true) . '.marker';
    }

    // ----------------------------------------------------------------
    // Row helpers (MySQL lane)
    // ----------------------------------------------------------------

    /** @param array<string, mixed> $where */
    protected function countRows(string $table, array $where): int
    {
        return db()->table($table)->where($where)->countAllResults();
    }

    /**
     * FK-safe teardown of every table the lane writes (rows only — the
     * schema belongs to the job's earlier migrate --all). DELETE FROM in
     * child-first order: MySQL TRUNCATE refuses tables referenced by
     * foreign keys (errno 1701) even when empty.
     *
     * F-06 (financial P0 wave CI feedback, run 51428563098): the finance
     * lane writes the ledger chain + payout reservations — entries ->
     * transactions -> payout_requests -> accounts, ALL before users
     * (ledger_accounts/payout_requests FK users; a missed table leaves
     * rows behind and every LATER test's teardown dies on the same FK).
     *
     * P1-RF-02 retry/recovery batch E CI feedback (run 51577797366): the
     * R8 lane deliberately leaves a durable refund_recovery_cases row —
     * it must precede refunds (FK refunds.id) or the teardown dies on
     * the FK, and the stale rows ALSO poison later reconcile scans (S1
     * counted 7 stale already-settled attempts). Same lesson class as
     * F-06 above: every table a lane writes, child-first.
     */
    /**
     * The child-first teardown order over the REAL MySQL schema — the
     * lane family's post-run cleanup (every lane's tearDown deletes
     * every table here, parents strictly after children).
     *
     * THE ORDER IS A DERIVED INVARIANT (D05-BUILD-01's rider root
     * cause, Lesson 83): for every foreign key in the schema contract
     * whose PARENT is teardown-deleted, the child must be deleted
     * FIRST — tests/architecture/ConcurrencyTeardownOrderGuardTest.php
     * proves it against the contract's own FK list on every run, so a
     * new table that forgets this list fails ITS OWN batch instead of
     * poisoning the family's teardowns (run 53293923150: the D05
     * articles omission killed 68 lanes; PM-RIDER-03's payout-profile
     * omission killed 53). The guard-completion entries (2027-01-02)
     * back-fill the ten latent omissions plus one latent ORDER break
     * the first derivation found — none yet exploded only because no
     * MySQL lane had yet written those rows. The SQLite master cleanup
     * (Table::truncateMaster) runs with foreign_keys OFF — no death —
     * and keeps the wider row-coverage list; THIS list is the MySQL
     * lane subset plus every FK child of a deleted parent.
     *
     * @var list<string>
     */
    public const TEARDOWN_TABLES = [
        'audit_logs',
        // FM-ST-03 lane (STOREFRONT Batch A): Identity token + Shield
        // identity rows, child-first before users (FK users.id).
        'identity_tokens',
        'auth_identities',
        // PM5-REM-02 lanes (2026-12-29): the outbox redelivery lane's
        // email attempts BEFORE outbox_events (FK outbox_event_id
        // RESTRICT), and the Creator pair's tables BEFORE users (FK
        // user_id RESTRICT — the submit/decision race lanes). Same
        // lesson class as F-06 above: every table a lane writes joins
        // the teardown child-first.
        'notification_attempts',
        'creator_profiles',
        'creator_applications',
        // PM-RIDER-03 lanes (2027-01-02): the payout-profile save race's
        // table BEFORE users (FK user_id RESTRICT — the same lesson class
        // as the Creator pair above; a missed table left every later
        // lane's teardown dying on the users FK, run 53169686270's 53
        // errors + the two residue-poisoned counts).
        'creator_payout_profiles',
        // Lesson 83 guard completion (2027-01-02): the remaining
        // users-children the derivation found absent — latent only
        // because no MySQL lane had yet written them. All child-first
        // before users (FK *_id RESTRICT); fx_rate_snapshots has been
        // latent since the D06 batch itself.
        'creator_stores',
        'creator_statements',
        'user_profiles',
        'fx_rate_snapshots',
        'outbox_events',
        'order_status_histories',
        // PM2-REM-01 lanes (2026-12-28): the fulfillment lanes' tables,
        // child-first — download_events BEFORE download_grants (FK
        // grant_id RESTRICT), download_grants BEFORE entitlements/
        // users/asset_versions (3 RESTRICT FKs), ENTITLEMENTS BEFORE
        // ASSET_VERSIONS (entitlements.asset_version_id RESTRICT — the
        // r2 cascade root: an asset_versions delete under live
        // entitlements aborts the teardown and every later lane stages
        // onto the survivors), license_snapshots BEFORE order_items/
        // product_license_options/license_templates, asset_versions
        // BEFORE assets/users. Same lesson class as F-06 above: every
        // table a lane writes joins the teardown child-first or the
        // first lane's teardown dies on the FK and poisons every later
        // lane.
        'download_events',
        'download_grants',
        // Lesson 83 guard completion: the asset chain's FK children the
        // derivation found absent — every one child-first before
        // asset_versions/assets/products (scan results + preview
        // derivatives -> asset_versions; upload sessions -> assets/
        // asset_versions/products/users; product_assets -> assets/
        // asset_versions/products).
        'asset_scan_results',
        'asset_upload_sessions',
        'asset_preview_derivatives',
        'product_assets',
        'entitlements',
        'license_snapshots',
        // order_items MOVED here (was after coupons — a latent ORDER
        // violation the derivation found): it must delete BEFORE
        // asset_versions (FK asset_version_id RESTRICT) while its own
        // children entitlements + license_snapshots delete before it.
        'order_items',
        'asset_versions',
        'assets',
        'ledger_entries',
        'finance_refund_allocation_creators',
        'finance_refund_allocations',
        'ledger_transactions',
        // Lesson 83 guard completion: payout_reconciliation_items
        // BEFORE payout_transactions (FK payout_transaction_id
        // RESTRICT) BEFORE payout_requests — both were absent (latent:
        // no MySQL payout lane had yet left rows).
        'payout_reconciliation_items',
        'payout_transactions',
        'payout_requests',
        'ledger_accounts',
        'refund_recovery_cases',
        'refunds',
        'payment_late_recoveries',
        'payment_transactions',
        'payment_webhook_events',
        'payment_attempts',
        // PM1-REM-01 lanes (2026-12-28): the money-creation lanes'
        // tables, child-first — checkout_sessions BEFORE orders/users
        // (FK buyer_id→users + the raw-DDL fk_checkout_sessions_order),
        // cart_items BEFORE product_license_options/products/carts (the
        // triple FK), carts before users, and Shield's groups rows
        // before users. Same lesson class as F-06 above: every table a
        // lane writes joins the teardown, or the FIRST lane's teardown
        // dies on the FK and poisons every later lane (run 52320852855:
        // 42/42 teardown errors from cart_items left referencing
        // product_license_options).
        'checkout_sessions',
        'cart_items',
        'carts',
        'auth_groups_users',
        // PM5-REM-01 lanes (2026-12-29): the coupon claim lane — the ledger
        // BEFORE coupons (FK coupon_id RESTRICT) and BEFORE orders
        // (FK order_id RESTRICT, deleted later in this list).
        'coupon_redemptions',
        'coupons',
        // D05-BUILD-01 (2027-01-02): the article-slug race lane — the
        // articles rows BEFORE users (FK author_id RESTRICT; the same
        // lesson class: the first lane's teardown died on the FK and
        // poisoned the whole family with 68 teardown errors).
        'articles',
        // PM3-REM-01 lanes (2026-12-28): the discovery pair's tables,
        // child-first (versions/styles/metadata before products and
        // families; the map tables before categories/tags).
        'product_versions',
        'collection_products',
        'collections',
        'product_tag_map',
        'product_category_map',
        'font_styles',
        'font_metadata',
        'product_license_options',
        'categories',
        'tags',
        // PM4-REM-01 lanes (2026-12-28): the post-purchase pair's tables,
        // child-first (reports before reviews — FK RESTRICT; items
        // before wishlists; reviews/wishlists before products/users).
        // analytics_events carries the CartUpsert children's direct
        // appends too (the PM3-CAT-08 carried note): it joins the list.
        'analytics_events',
        'review_reports',
        'reviews',
        'wishlist_items',
        'wishlists',
        'products',
        'font_families',
        'license_templates',
        'orders',
        'users',
    ];

    private function cleanConcurrencyTables(): void
    {
        $db = db_connect();

        foreach (self::TEARDOWN_TABLES as $table) {
            $db->query('DELETE FROM ' . $db->escapeIdentifiers($table));
        }
    }
}
