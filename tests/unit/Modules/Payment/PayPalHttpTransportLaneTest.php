<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use Modules\Payment\Infrastructure\Adapters\PayPal\CurlPayPalHttpTransport;
use Modules\Payment\Infrastructure\Adapters\PayPal\PayPalEnvironment;
use Modules\Payment\Infrastructure\Adapters\PayPal\PayPalOAuthToken;
use Modules\Payment\Infrastructure\Adapters\PayPal\PayPalPaymentGateway;
use Tests\Support\Payment\FixedClock;
use Tests\Support\TestCase;

/**
 * MOCK PayPal HTTP lane (PAY-005 wave 4) — the REAL production transport
 * (CurlPayPalHttpTransport, actual cURL over an actual socket) exercised
 * against a standalone fake PayPal HTTP server on 127.0.0.1 (the fake
 * clamd server pattern). This lane is explicitly labeled MOCK: it proves
 * the transport + adapter request/response exchange at the protocol
 * level (header assembly, status parsing, failure mapping) and NOTHING
 * about live/sandbox connectivity — that verification is owner-side per
 * docs/audit/EXTERNAL-INTEGRATION-PLAN.md.
 *
 * Loopback posture: the transport allows plain http:// ONLY for loopback
 * hosts — the same lane also proves a REMOTE plain-http URL is refused
 * by the cURL protocol mask before any connection exists.
 *
 * @covers PAY-005
 */
final class PayPalHttpTransportLaneTest extends TestCase
{
    private const CLIENT_ID = 'client-id-http-lane';

    private const CLIENT_SECRET = 'client-secret-http-lane';

    private int $port;

    /** @var resource|null */
    private $server = null;

    /** @var list<string> artifacts of this test's server (cleanup in tearDown) */
    private array $artifacts = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->port = random_int(21000, 24000);
    }

    protected function tearDown(): void
    {
        $this->stopServer();

        foreach ($this->artifacts as $file) {
            @unlink($file);
        }
        $this->artifacts = [];

        parent::tearDown();
    }

    public function testTheRealCurlTransportCapturesOverHttpAgainstTheFakeServer(): void
    {
        $this->launchServer('completed');

        $status = $this->gateway()->capture('PAYID-HTTP-1', 'cap-http-lane-key-1');

        $this->assertSame('succeeded', $status->status);
        $this->assertSame('CAPTURE-HTTP-LANE', $status->providerTxnId);
        $this->assertSame(4500, $status->amountMinor);
        $this->assertSame('USD', $status->currency);

        $journal = $this->journal();

        // Request #0 = the OAuth token; request #1 = the capture POST.
        $this->assertCount(2, $journal);
        $this->assertSame('POST', $journal[0]['method']);
        $this->assertSame('/v1/oauth2/token', $journal[0]['path']);
        $this->assertSame('grant_type=client_credentials', $journal[0]['body']);
        $this->assertSame('POST', $journal[1]['method']);
        $this->assertSame('/v2/checkout/orders/PAYID-HTTP-1/capture', $journal[1]['path']);
        $this->assertSame('cap-http-lane-key-1', $journal[1]['headers']['PayPal-Request-Id']);
        $this->assertSame('Bearer http-lane-token', $journal[1]['headers']['Authorization']);
    }

    public function testDeclinedCaptureMapsFailedThroughTheRealTransport(): void
    {
        $this->launchServer('declined');

        $status = $this->gateway()->capture('PAYID-HTTP-1', 'cap-http-lane-key-2');

        $this->assertSame('failed', $status->status);
        $this->assertSame('CAPTURE-HTTP-LANE', $status->providerTxnId);
    }

    public function testTheUnapprovedOrderFailsClosedThroughTheRealTransport(): void
    {
        $this->launchServer('unapproved');

        $this->expectException(GatewayUnavailable::class);
        $this->expectExceptionMessage('HTTP 422');

        $this->gateway()->capture('PAYID-HTTP-1', 'cap-http-lane-key-3');
    }

    public function testGarbageResponsesFailClosed(): void
    {
        $this->launchServer('garbage');

        $this->expectException(GatewayUnavailable::class);

        $this->gateway()->capture('PAYID-HTTP-1', 'cap-http-lane-key-4');
    }

    public function testDroppedConnectionsFailClosed(): void
    {
        $this->launchServer('drop');

        $this->expectException(GatewayUnavailable::class);

        $this->gateway()->capture('PAYID-HTTP-1', 'cap-http-lane-key-5');
    }

    public function testOAuthFailuresFailClosedBeforeAnyCaptureCall(): void
    {
        $this->launchServer('token-fail');

        $this->expectException(GatewayUnavailable::class);

        $this->gateway()->capture('PAYID-HTTP-1', 'cap-http-lane-key-6');
    }

    /**
     * The security posture itself: a REMOTE plain-http URL is refused by
     * the cURL protocol mask before any connection is attempted — the
     * loopback allowance can never relax the remote https-only rule.
     */
    public function testRemotePlainHttpIsRefusedByTheProtocolMask(): void
    {
        $transport = new CurlPayPalHttpTransport(2, 5);

        $this->expectException(\Modules\Payment\Infrastructure\Adapters\PayPal\PayPalTransportFailure::class);
        $this->expectExceptionMessage('Protocol');

        $transport->send(
            'POST',
            'http://api-m.sandbox.paypal.com/v2/checkout/orders/PAYID-HTTP-1/capture',
            ['Content-Type' => 'application/json'],
            '',
        );
    }

    // ----------------------------------------------------------------
    // Server lifecycle (fake clamd server pattern)
    // ----------------------------------------------------------------

    /**
     * Start the fake PayPal HTTP server as a REAL child process
     * (proc_open, the very PHP_BINARY running the suite — the fake
     * clamd server pattern) and wait for its ready marker.
     * clearstatcache() every poll: phpunit's stat cache would otherwise
     * keep answering the cached negative forever.
     */
    private function launchServer(string $mode): void
    {
        $this->stopServer();

        $serverScript = realpath(dirname(__DIR__, 3) . '/_support/Payment/fake_paypal_http_server.php');
        $readyMarker  = dirname(__DIR__, 3) . '/_support/Payment/' . $this->port . '.ready';
        $errorFile    = dirname(__DIR__, 3) . '/_support/Payment/' . $this->port . '.err';
        $journalFile  = dirname(__DIR__, 3) . '/_support/Payment/' . $this->port . '.journal';

        foreach ([$readyMarker, $errorFile, $journalFile] as $file) {
            @unlink($file);
            $this->artifacts[] = $file;
        }

        $this->server = proc_open(
            [PHP_BINARY, (string) $serverScript, (string) $this->port, $mode],
            [
                1 => ['file', '/dev/null', 'w'], // stdout: discarded
                2 => ['file', '/dev/null', 'w'], // stderr: server self-logs to .err instead
            ],
            $pipes,
        );

        $this->assertIsResource($this->server, 'fake PayPal HTTP server process failed to spawn');

        $deadline = microtime(true) + 15.0;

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
            'fake PayPal HTTP server did not become ready (port %d, mode %s, php %s). Server self-log: %s',
            $this->port,
            $mode,
            PHP_BINARY,
            $diagnostics,
        ));
    }

    private function stopServer(): void
    {
        if ($this->server !== null && is_resource($this->server)) {
            $status = proc_get_status($this->server);

            if ($status['running'] ?? false) {
                proc_terminate($this->server);
            }

            proc_close($this->server);
            $this->server = null;
        }
    }

    private function gateway(): PayPalPaymentGateway
    {
        $transport   = new CurlPayPalHttpTransport(2, 5);
        $environment = new PayPalEnvironment(
            'http://127.0.0.1:' . $this->port,
            self::CLIENT_ID,
            self::CLIENT_SECRET,
            'webhook-id-http-lane',
        );
        $clock = new FixedClock();

        return new PayPalPaymentGateway(
            $environment,
            $transport,
            new PayPalOAuthToken($environment, $transport, $clock),
            $clock,
        );
    }

    /** @return list<array{method: string, path: string, headers: array<string, string>, body: string}> */
    private function journal(): array
    {
        $file = dirname(__DIR__, 3) . '/_support/Payment/' . $this->port . '.journal';

        self::assertFileExists($file, 'The fake PayPal HTTP server journal is missing — no requests reached it.');

        $entries = [];

        foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if ($line === '') {
                continue;
            }

            $decoded = json_decode($line, true);
            $entries[] = is_array($decoded) ? $decoded : [];
        }

        return $entries;
    }
}
