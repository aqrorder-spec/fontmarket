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
}
