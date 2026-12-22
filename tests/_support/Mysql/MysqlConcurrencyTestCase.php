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
        $exit   = (int) $status['exitcode'];
        proc_close($child['proc']);

        $lines = array_values(array_filter(array_map('trim', explode("\n", $stdout))));
        $last  = $lines === [] ? '' : $lines[count($lines) - 1];
        $this->assertNotSame('', $last, sprintf('%s produced no outcome line. stderr: %s', $label, substr($stderr, -400)));

        $decoded = json_decode($last, true);
        $this->assertIsArray($decoded, sprintf('%s outcome line is JSON. raw: %s', $label, substr($last, 0, 400)));

        /** @var array<string, mixed> $decoded */
        return $decoded;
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
        fclose($child['stdout']);
        fclose($child['stderr']);
    }

    protected function awaitMarker(string $path, string $what): void
    {
        $deadline = time() + self::MARKER_TIMEOUT_SECONDS;

        while (! is_file($path)) {
            $this->assertLessThan($deadline, time(), sprintf('Timed out waiting for the %s marker.', $what));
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
     */
    private function cleanConcurrencyTables(): void
    {
        $tables = [
            'audit_logs',
            'outbox_events',
            'order_status_histories',
            'refunds',
            'payment_transactions',
            'payment_webhook_events',
            'payment_attempts',
            'order_items',
            'orders',
            'users',
        ];

        $db = db_connect();

        foreach ($tables as $table) {
            $db->query('DELETE FROM ' . $db->escapeIdentifiers($table));
        }
    }
}
