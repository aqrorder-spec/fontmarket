<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Infrastructure\Adapters\Scanning\ClamdAssetScanner;
use Modules\Asset\Infrastructure\Adapters\Scanning\ScannerUnavailable;
use Modules\Asset\Domain\Enums\ScanVerdict;
use Modules\Asset\Domain\ValueObjects\ScanSubject;
use Tests\Support\TestCase;

/**
 * ClamdAssetScanner lanes — PROTOCOL-LEVEL MOCK: the scanner runs
 * against a local socket server that speaks the real clamd INSTREAM
 * protocol (scripted verdicts; see tests/_support/Asset/
 * fake_clamd_server.php). These lanes prove the adapter's protocol
 * implementation and its FAIL-CLOSED policy (unreachable / timeout /
 * garbage NEVER become a pass). Verification against a real ClamAV
 * deployment is owner-side per docs/audit/EXTERNAL-INTEGRATION-PLAN.md.
 *
 * @covers STR-006 (ADR-0023: local antivirus = ClamAV clamd)
 */
final class ClamdAssetScannerTest extends TestCase
{
    private string $stagingFile;

    /** @var array<int, string> ports started this test (cleanup in tearDown) */
    private array $startedPorts = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->stagingFile = tempnam(sys_get_temp_dir(), 'fm-clamd-test-');

        file_put_contents($this->stagingFile, 'font-bytes-payload' . str_repeat('x', 1024));
    }

    protected function tearDown(): void
    {
        @unlink($this->stagingFile);

        foreach ($this->startedPorts as $port) {
            @unlink(__DIR__ . '/../../../_support/Asset/' . $port . '.ready');
            @unlink(__DIR__ . '/../../../_support/Asset/' . $port . '.received');
            @unlink(__DIR__ . '/../../../_support/Asset/' . $port . '.err');
        }

        parent::tearDown();
    }

    private function subject(): ScanSubject
    {
        return new ScanSubject(
            stagingPath: $this->stagingFile,
            objectKey: 'quarantine/2Nn7wZscZ4kxJ2CcBMV3JK.zip',
            checksumSha256: hash('sha256', 'irrelevant-to-this-lane'),
            sizeBytes: (int) filesize($this->stagingFile),
            contentType: 'application/zip',
        );
    }

    /**
     * Start the fake clamd as a REAL child process (proc_open, the very
     * PHP_BINARY running the suite — works identically in the local
     * sandbox and on the GitHub runner) and wait for its ready marker.
     * The server self-logs to <port>.err; on a readiness timeout the
     * failure message carries those diagnostics.
     */
    private function fakeClamd(int $port, string $mode): void
    {
        $this->startedPorts[] = $port;

        $serverScript = realpath(__DIR__ . '/../../../_support/Asset/fake_clamd_server.php');
        $readyMarker  = __DIR__ . '/../../../_support/Asset/' . $port . '.ready';
        $errorFile    = __DIR__ . '/../../../_support/Asset/' . $port . '.err';

        @unlink($readyMarker);
        @unlink($errorFile);

        $process = proc_open(
            [PHP_BINARY, (string) $serverScript, (string) $port, $mode],
            [
                1 => ['file', '/dev/null', 'w'], // stdout: discarded
                2 => ['file', '/dev/null', 'w'], // stderr: server self-logs to .err instead
            ],
            $pipes,
        );

        $this->assertIsResource($process, 'fake clamd server process failed to spawn');

        $deadline = microtime(true) + 15;

        while (microtime(true) < $deadline) {
            clearstatcache(); // fresh stat every poll — never a cached negative

            if (is_file($readyMarker)) {
                return;
            }

            usleep(50000);
        }

        $diagnostics = is_file($errorFile)
            ? (string) file_get_contents($errorFile)
            : '(no .err file — the server never even booted)';

        $this->fail(sprintf(
            'fake clamd server did not become ready (port %d, mode %s, php %s). Server self-log: %s',
            $port,
            $mode,
            PHP_BINARY,
            $diagnostics,
        ));
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $name = stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr((string) $name, (int) strrpos((string) $name, ':') + 1);
    }

    // ----------------------------------------------------------------
    // Verdicts
    // ----------------------------------------------------------------

    public function testCleanVerdictMapsToPassed(): void
    {
        $port = self::freePort();
        $this->fakeClamd($port, 'ok');

        $outcome = $this->scanner($port)->scan($this->subject());

        $this->assertSame('clamd', $outcome->scanner);
        $this->assertSame(ScanVerdict::PASSED, $outcome->verdict);
        $this->assertStringContainsString('no signature matched', $outcome->findings);
    }

    public function testInfectedVerdictMapsToRejectedWithTheSignature(): void
    {
        $port = self::freePort();
        $this->fakeClamd($port, 'infected');

        $outcome = $this->scanner($port)->scan($this->subject());

        $this->assertSame(ScanVerdict::REJECTED, $outcome->verdict);
        $this->assertStringContainsString('Eicar-Test-Signature', $outcome->findings);
        $this->assertStringContainsString('FOUND', $outcome->findings);
    }

    public function testTheServerReceivedTheExactQuarantinedBytes(): void
    {
        $port = self::freePort();
        $this->fakeClamd($port, 'ok');

        $this->scanner($port)->scan($this->subject());

        $receivedFile = realpath(__DIR__ . '/../../../_support/Asset/' . $port . '.received');

        $this->assertNotFalse($receivedFile, 'the fake clamd recorded the streamed bytes');

        $this->assertSame(
            (string) file_get_contents($this->stagingFile),
            (string) file_get_contents((string) $receivedFile),
            'INSTREAM carried the quarantined bytes byte-exactly (chunked + NUL-terminated).',
        );

        @unlink((string) $receivedFile);
    }

    // ----------------------------------------------------------------
    // FAIL-CLOSED: unavailable / timeout / garbage never become a pass
    // ----------------------------------------------------------------

    public function testUnreachableEngineFailsClosed(): void
    {
        $port = self::freePort(); // nothing listens there

        $this->expectException(ScannerUnavailable::class);
        $this->expectExceptionMessage('scan NOT completed');

        $this->scanner($port, timeout: 1)->scan($this->subject());
    }

    public function testTimeoutFailsClosed(): void
    {
        $port = self::freePort();
        $this->fakeClamd($port, 'hang');

        $this->expectException(ScannerUnavailable::class);
        $this->expectExceptionMessage('timed out');

        $this->scanner($port, timeout: 1)->scan($this->subject());

        @unlink((string) realpath(__DIR__ . '/../../../_support/Asset/' . $port . '.received'));
    }

    public function testGarbageReplyFailsClosed(): void
    {
        $port = self::freePort();
        $this->fakeClamd($port, 'garbage');

        $this->expectException(ScannerUnavailable::class);
        $this->expectExceptionMessage('protocol failure');

        $this->scanner($port)->scan($this->subject());

        @unlink((string) realpath(__DIR__ . '/../../../_support/Asset/' . $port . '.received'));
    }

    public function testDroppedConnectionFailsClosed(): void
    {
        $port = self::freePort();
        $this->fakeClamd($port, 'drop');

        $this->expectException(ScannerUnavailable::class);

        $this->scanner($port, timeout: 2)->scan($this->subject());

        @unlink((string) realpath(__DIR__ . '/../../../_support/Asset/' . $port . '.received'));
    }

    /**
     * HARN-04 (P1, the security remediation): a mid-stream READ ERROR
     * (fread === false — distinct from the normal EOF '') on the staged
     * bytes must fail closed BEFORE the zero-length terminator: the
     * complete bytes were never sent, so no clean verdict may be
     * returned. The fake clamd is in 'ok' mode — it WOULD verdict OK
     * for whatever it received — which is exactly the false-clean
     * condition the old loop produced (the red state).
     */
    public function testAMidStreamReadErrorFailsClosedNeverPassed(): void
    {
        $port = self::freePort();
        $this->fakeClamd($port, 'ok');

        try {
            $this->scanner($port)->scan(self::failReadSubject());

            self::fail('a mid-stream read error must fail closed — never a clean verdict for bytes that were never scanned');
        } catch (ScannerUnavailable $unavailable) {
            self::assertStringContainsString('read failed mid-stream', $unavailable->getMessage());
            self::assertStringContainsString('scan NOT completed', $unavailable->getMessage());
        }
    }

    /**
     * HARN-04 evidence lane: the wire carried exactly the first partial
     * chunk and the zero-length terminator NEVER fired — the fake
     * server's recorded payload proves the incomplete stream (a
     * complete stream would equal the full 64 KiB stat'ed size).
     */
    public function testAMidStreamReadErrorStreamsOnlyThePartialBytesNeverTheTerminator(): void
    {
        $port = self::freePort();
        $this->fakeClamd($port, 'ok');

        try {
            $this->scanner($port)->scan(self::failReadSubject());

            self::fail('a mid-stream read error must fail closed');
        } catch (ScannerUnavailable) {
            // the fail-closed lane above asserts the message
        }

        $receivedPath = __DIR__ . '/../../../_support/Asset/' . $port . '.received';

        // The server writes .received after it sees the client's EOF —
        // poll briefly (the client's socket closes on exception unwind).
        $deadline = microtime(true) + 10;

        while (microtime(true) < $deadline) {
            clearstatcache();

            if (is_file($receivedPath)) {
                break;
            }

            usleep(50000);
        }

        self::assertFileExists($receivedPath, 'the fake clamd must record the streamed bytes');

        // Exactly the first partial chunk (4096 'a's) — never the whole
        // 65536-byte file, and no terminator-induced extra data.
        self::assertSame(
            str_repeat('a', 4096),
            (string) file_get_contents($receivedPath),
            'only the partial chunk ever reached clamd — the terminator was never sent',
        );
    }

    public function testMissingStagingFileFailsClosedBeforeAnyConnection(): void
    {
        $subject = new ScanSubject(
            stagingPath: '/nonexistent/quarantine/object.zip',
            objectKey: 'quarantine/2Nn7wZscZ4kxJ2CcBMV3JK.zip',
            checksumSha256: 'irrelevant',
            sizeBytes: 10,
            contentType: 'application/zip',
        );

        $this->expectException(ScannerUnavailable::class);
        $this->expectExceptionMessage('could not be read');

        $this->scanner(self::freePort())->scan($subject);
    }

    private function scanner(int $port, int $timeout = 5): ClamdAssetScanner
    {
        return new ClamdAssetScanner(
            host: '127.0.0.1',
            port: $port,
            unixSocket: '/nonexistent/clamd.ctl',
            timeoutSeconds: $timeout,
        );
    }

    /**
     * A ScanSubject over the `failread://` wrapper: is_file() passes via
     * url_stat, fopen() opens via the wrapper, and fread() returns one
     * partial chunk then FALSE — a read ERROR, not EOF. Deterministic
     * by construction on PHP 8.4 (the wrapper's stream_read returning
     * false propagates as fread() === false — the php-src path
     * userspace.c IS_FALSE → -1 → read_to_str → NULL → RETURN_FALSE,
     * verified against the php-src sources; not a timing-dependent
     * assertion).
     */
    private static function failReadSubject(): ScanSubject
    {
        self::registerFailReadStream();

        return new ScanSubject(
            stagingPath: 'failread://staging/object.bin',
            objectKey: 'quarantine/2Nn7wZscZ4kxJ2CcBMV3JK.bin',
            checksumSha256: null,
            sizeBytes: 65536,
            contentType: 'application/octet-stream',
        );
    }

    private static function registerFailReadStream(): void
    {
        if (! in_array('failread', stream_get_wrappers(), true)) {
            stream_wrapper_register('failread', FailReadStreamWrapper::class);
        }
    }
}

/**
 * Stream wrapper for the HARN-04 mid-stream read-error lanes: the
 * first fread() returns a 4096-byte chunk; the second returns FALSE —
 * a READ ERROR, distinct from EOF ('') at exactly the seam the adapter
 * must discriminate. Test infrastructure only; never registered in
 * production bindings.
 */
final class FailReadStreamWrapper
{
    public $context;

    private int $reads = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_read(int $count): string|false
    {
        $this->reads++;

        if ($this->reads === 1) {
            return str_repeat('a', min($count, 4096));
        }

        return false; // READ ERROR — not EOF
    }

    public function stream_eof(): bool
    {
        return $this->reads >= 2;
    }

    /** @return array<string, int>|false */
    public function stream_stat()
    {
        return self::fakeStat();
    }

    /** @return array<string, int>|false */
    public function url_stat(string $path, int $flags)
    {
        return self::fakeStat();
    }

    /** @return array<string, int> */
    private static function fakeStat(): array
    {
        return [
            'dev'     => 0,
            'ino'     => 0,
            'mode'   => 0100644, // a regular file — is_file() passes
            'nlink'  => 1,
            'uid'    => 0,
            'gid'    => 0,
            'rdev'   => 0,
            'size'   => 65536,
            'atime'  => 0,
            'mtime'  => 0,
            'ctime'  => 0,
            'blksize' => 4096,
            'blocks' => 128,
        ];
    }
}
