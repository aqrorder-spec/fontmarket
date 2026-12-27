<?php

declare(strict_types=1);

namespace Tests\Support\Asset\S3;

/**
 * The S3-M10 local reference-server process: spawns the standalone
 * SigV4-verifying router (local-s3-reference-server.php) on a free
 * loopback port through the PHP built-in server, passes the FAKE
 * credential set + the store/flag paths through the spawn environment
 * (the test and the server agree BY CONSTRUCTION — one environment
 * array is the single source), probes readiness, and tears down cleanly
 * (the process, the store file, the fail flag).
 *
 * S3-M11 extensions: the spawner also owns the request-posture journal
 * file (recordedRequests() — the wire evidence reader) and the
 * truncate-next-GET flag (truncateNextGet() — the deterministic partial
 * transfer control); both are spawn-env passed and torn down with the
 * server.
 *
 * @covers S3-M10 S3-M11
 */
final class LocalS3ServerProcess
{
    public const SERVER_VERSION = '1.1.0-s3-m11';

    private const ROUTER = __DIR__ . '/local-s3-reference-server.php';

    /** @var resource|null */
    private $process = null;

    /** @var array<int, resource> */
    private array $pipes = [];

    private string $endpoint = '';

    private string $storePath = '';

    private string $failFlag = '';

    private string $reqLogPath = '';

    private string $truncateFlag = '';

    /**
     * @param array{accessKey: string, secretKey: string, region: string, bucket: string} $config
     */
    public static function start(array $config): self
    {
        $server             = new self();
        $server->storePath  = (string) (tempnam(sys_get_temp_dir(), 'fm-s3-proof-store-') ?: '');
        $server->failFlag   = (string) (tempnam(sys_get_temp_dir(), 'fm-s3-proof-flag-') ?: '');
        $server->reqLogPath = (string) (tempnam(sys_get_temp_dir(), 'fm-s3-proof-reqlog-') ?: '');
        $server->truncateFlag = (string) (tempnam(sys_get_temp_dir(), 'fm-s3-proof-trunc-') ?: '');

        // The flags must NOT exist initially — the router treats their mere
        // existence as the control signal (tempnam creates them).
        if (is_file($server->failFlag)) {
            @unlink($server->failFlag);
        }

        if (is_file($server->truncateFlag)) {
            @unlink($server->truncateFlag);
        }

        $server->endpoint   = '127.0.0.1:' . $server->freePort();

        $environment = array_merge(getenv() ?: [], [
            'S3_PROOF_STORE'     => $server->storePath,
            'S3_PROOF_FAIL_FLAG' => $server->failFlag,
            'S3_PROOF_REQ_LOG'     => $server->reqLogPath,
            'S3_PROOF_TRUNCATE_FLAG' => $server->truncateFlag,
            'S3_PROOF_ACCESS_KEY' => (string) $config['accessKey'],
            'S3_PROOF_SECRET_KEY' => (string) $config['secretKey'],
            'S3_PROOF_REGION'     => (string) $config['region'],
            'S3_PROOF_BUCKET'     => (string) $config['bucket'],
        ]);

        $descriptor = [
            0 => ['pipe', 'rb'],
            1 => ['pipe', 'wb'],
            2 => ['pipe', 'wb'],
        ];

        $server->process = proc_open(
            [PHP_BINARY, '-d', 'error_reporting=E_ALL', '-d', 'display_errors=1', '-S', $server->endpoint, self::ROUTER],
            $descriptor,
            $server->pipes,
            dirname(self::ROUTER),
            $environment,
        );

        if (! is_resource($server->process)) {
            throw new \RuntimeException('The local S3 reference server could not be spawned.');
        }

        // Close the stdin/stdout/stderr pipes we never read (the server's
        // own stderr chatter must not deadlock the pipe buffer).
        foreach ($server->pipes as $pipe) {
            @fclose($pipe);
        }
        $server->pipes = [];

        $server->awaitReady();

        return $server;
    }

    /** The loopback host:port the adapter targets. */
    public function endpoint(): string
    {
        return $this->endpoint;
    }

    /** Force the NEXT delete to answer HTTP 500 once (the durable-retry lane). */
    public function failNextDelete(): void
    {
        touch($this->failFlag);
    }

    /** S3-M11: force the NEXT GET to deliver only HALF the announced Content-Length (curl 18 — the partial-transfer lane). */
    public function truncateNextGet(): void
    {
        touch($this->truncateFlag);
    }

    /**
     * S3-M11: the recorded request-posture journal (method, uri,
     * content-length, body bytes — one JSON entry per served request, in
     * arrival order). Posture facts only; the server never journals
     * credentials or signatures.
     *
     * @return list<array{method: string, uri: string, content_length: ?string, body_bytes: int, ts: string}>
     */
    public function recordedRequests(): array
    {
        if ($this->reqLogPath === '' || ! is_file($this->reqLogPath)) {
            return [];
        }

        $entries = [];

        foreach (file($this->reqLogPath) ?: [] as $line) {
            $line = trim((string) $line);

            if ($line === '') {
                continue;
            }

            $decoded = json_decode($line, true);

            if (is_array($decoded)) {
                $entries[] = $decoded;
            }
        }

        return $entries;
    }

    /** Write the runtime evidence manifest (the S3-M10 recording duty). */
    public function writeEvidence(string $path): void
    {
        @mkdir(dirname($path), 0775, true);

        file_put_contents($path, json_encode([
            'php_version'    => PHP_VERSION,
            'os_family'      => PHP_OS_FAMILY,
            'server'         => 'LocalS3ReferenceServer (pure-PHP, SigV4-verifying)',
            'server_version' => self::SERVER_VERSION,
            'endpoint'       => $this->endpoint,
            'credentials'     => 'fake',
            'started_at_utc' => gmdate('c'),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        }

        foreach ([$this->storePath, $this->failFlag, $this->reqLogPath, $this->truncateFlag] as $file) {
            if ($file !== '' && is_file($file)) {
                @unlink($file);
            }
        }
    }

    public function __destruct()
    {
        $this->stop();
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    private function freePort(): int
    {
        // Deterministic probe: bind-and-release a loopback port (the tiny
        // race window is guarded by the readiness check + the run-scoped
        // failure message if the server loses the bind).
        for ($candidate = 41000; $candidate < 65535; $candidate++) {
            $probe = @stream_socket_server('tcp://127.0.0.1:' . $candidate, $errno, $errstr, STREAM_SERVER_BIND);

            if ($probe !== false) {
                fclose($probe);

                return $candidate;
            }
        }

        throw new \RuntimeException('No free loopback port could be allocated for the reference server.');
    }

    private function awaitReady(): void
    {
        $deadline = microtime(true) + 5.0;

        while (microtime(true) < $deadline) {
            $probe = @fsockopen('127.0.0.1', (int) substr($this->endpoint, (int) strpos($this->endpoint, ':') + 1), $errno, $errstr, 0.25);

            if ($probe !== false) {
                fclose($probe);

                return;
            }

            // The process may have died (a stolen port) — surface it now.
            if (! is_resource($this->process) || proc_get_status($this->process)['running'] === false) {
                throw new \RuntimeException('The local S3 reference server died during startup (endpoint ' . $this->endpoint . ').');
            }

            usleep(50_000);
        }

        throw new \RuntimeException('The local S3 reference server did not become ready within 5s (endpoint ' . $this->endpoint . ').');
    }
}
