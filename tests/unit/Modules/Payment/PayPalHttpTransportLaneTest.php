<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayRequest;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use Modules\Payment\Infrastructure\Adapters\PayPal\CurlPayPalHttpTransport;
use Modules\Payment\Infrastructure\Adapters\PayPal\PayPalEnvironment;
use Modules\Payment\Infrastructure\Adapters\PayPal\PayPalOAuthToken;
use Modules\Payment\Infrastructure\Adapters\PayPal\PayPalPaymentGateway;
use Tests\Support\Payment\FixedClock;
use Tests\Support\Payment\LoopbackPayPalHttpTransport;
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
 * P1-RF-02 (financial P1 follow-up, Batch B) — the SAME lane now proves
 * the REFUND contract at the protocol level: the fake server answers
 * /v2/payments/captures/{id}/refund + /v2/payments/refunds/{id} with
 * movement ids DERIVED from the PayPal-Request-Id operation key (same
 * key -> the SAME movement replayed, distinct keys on the SAME capture
 * and amount -> DISTINCT movements — the amount-derived-key P1 defect
 * made visible and closed at the wire), and the refund-resource lookup
 * resolves custom_id + the original capture over the real transport.
 *
 * P2-FIN-RR-11: the adapter's configured origin stays the REAL sandbox
 * HTTPS origin (the strict up-link trust anchor); a test-only transport
 * decorator routes the socket call to the loopback mock server, so the
 * adapter parses the same configured-origin link shape as production.
 *
 * @covers PAY-005
 * @covers P1-RF-02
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
    // P1-RF-02 — the refund lane over the REAL transport (mock server)
    // ----------------------------------------------------------------

    public function testTheRealCurlTransportRefundsAgainstTheFakePayPalServer(): void
    {
        $this->launchServer('completed');

        $refundRef = 'RF-00000000000000000000A1';

        $result = $this->gateway()->refund(new RefundGatewayRequest(
            'CAPTURE-HTTP-LANE',
            4500,
            'USD',
            'http-lane refund reason',
            $refundRef,
            RefundGatewayRequest::deriveProviderRequestId($refundRef),
        ));

        $this->assertSame('processed', $result->status);
        $this->assertSame('COMPLETED', $result->rawStatus);
        $this->assertNotSame('', $result->refundId);

        $journal = $this->journal();

        // Request #0 = the OAuth token; request #1 = the refund POST.
        $this->assertCount(2, $journal);
        $this->assertSame('POST', $journal[1]['method']);
        $this->assertSame('/v2/payments/captures/CAPTURE-HTTP-LANE/refund', $journal[1]['path']);
        $this->assertSame(
            'refund-' . $refundRef,
            $journal[1]['headers']['PayPal-Request-Id'],
            'The operation key — NOT capture+amount — rides PayPal-Request-Id at the protocol level.',
        );
        $this->assertSame('Bearer http-lane-token', $journal[1]['headers']['Authorization']);

        $body = (array) json_decode((string) $journal[1]['body'], true);

        $this->assertSame($refundRef, $body['custom_id'], 'The stable marketplace operation reference rides the documented custom_id correlation field.');
        $this->assertSame('USD', $body['amount']['currency_code']);
        $this->assertSame('45.00', $body['amount']['value']);
    }

    /**
     * THE protocol-level replay posture: retrying the SAME operation
     * (same persisted refundRef -> same derived key) answers the SAME
     * provider movement — one operation, one movement, however many
     * network retries the ambiguous-timeout ladder takes.
     */
    public function testTheSameOperationKeyReplaysTheSameProviderMovement(): void
    {
        $this->launchServer('completed');

        $refundRef = 'RF-00000000000000000000A1';
        $request   = new RefundGatewayRequest(
            'CAPTURE-HTTP-LANE',
            4500,
            'USD',
            'ambiguous-timeout retry',
            $refundRef,
            RefundGatewayRequest::deriveProviderRequestId($refundRef),
        );

        $gateway = $this->gateway();
        $first   = $gateway->refund($request);
        $replay  = $gateway->refund($request);

        $this->assertSame(
            $first->refundId,
            $replay->refundId,
            'SAME operation key -> the SAME provider movement (the idempotent replay).',
        );

        $journal = $this->journal();

        // OAuth + the original POST + the replayed POST — both carrying
        // the SAME operation key.
        $this->assertCount(3, $journal);
        $this->assertSame('refund-' . $refundRef, $journal[1]['headers']['PayPal-Request-Id']);
        $this->assertSame('refund-' . $refundRef, $journal[2]['headers']['PayPal-Request-Id']);
    }

    /**
     * THE P1 defect closed at the wire: two DISTINCT same-amount
     * operations on ONE capture (distinct refundRefs -> distinct keys)
     * are DISTINCT provider movements — never one shared replay.
     */
    public function testTwoDistinctSameAmountRefundOperationsAreDistinctProviderMovements(): void
    {
        $this->launchServer('completed');

        $gateway = $this->gateway();

        $a = 'RF-00000000000000000000A1';
        $b = 'RF-00000000000000000000B1';

        $first  = $gateway->refund(new RefundGatewayRequest('CAPTURE-HTTP-LANE', 4500, 'USD', 'a', $a, RefundGatewayRequest::deriveProviderRequestId($a)));
        $second = $gateway->refund(new RefundGatewayRequest('CAPTURE-HTTP-LANE', 4500, 'USD', 'b', $b, RefundGatewayRequest::deriveProviderRequestId($b)));

        $this->assertNotSame(
            $first->refundId,
            $second->refundId,
            'Same capture + same amount, but distinct operation identities -> DISTINCT movements.',
        );

        $journal = $this->journal();

        // OAuth + the two refund POSTs, each carrying its OWN key.
        $this->assertCount(3, $journal);
        $this->assertSame('refund-' . $a, $journal[1]['headers']['PayPal-Request-Id']);
        $this->assertSame($a, json_decode((string) $journal[1]['body'], true)['custom_id']);
        $this->assertSame('refund-' . $b, $journal[2]['headers']['PayPal-Request-Id']);
        $this->assertSame($b, json_decode((string) $journal[2]['body'], true)['custom_id']);
    }

    /**
     * The refund-resource lookup (the webhook fallback's exact
     * correlation source) over the real transport: custom_id + the
     * original capture resolve from the movement's resource.
     */
    public function testTheRefundResourceLookupTravelsTheRealTransportAndResolvesIdentity(): void
    {
        $this->launchServer('completed');

        $refundRef = 'RF-00000000000000000000A1';
        $gateway   = $this->gateway();

        $movement = $gateway->refund(new RefundGatewayRequest(
            'CAPTURE-HTTP-LANE',
            4500,
            'USD',
            'resource lookup',
            $refundRef,
            RefundGatewayRequest::deriveProviderRequestId($refundRef),
        ));

        $resource = $gateway->refundResource($movement->refundId);

        $this->assertNotNull($resource);
        $this->assertSame($movement->refundId, $resource->refundId);
        $this->assertSame($refundRef, $resource->customId, 'The movement carries the marketplace operation reference in custom_id.');
        $this->assertSame('CAPTURE-HTTP-LANE', $resource->captureId, 'The up link resolves the ORIGINAL capture.');
        $this->assertSame(4500, $resource->amountMinor);
        $this->assertSame('USD', $resource->currency);

        $journal = $this->journal();

        // OAuth + the refund POST + the resource GET.
        $this->assertCount(3, $journal);
        $this->assertSame('GET', $journal[2]['method']);
        $this->assertSame('/v2/payments/refunds/' . $movement->refundId, $journal[2]['path']);
        $this->assertSame('Bearer http-lane-token', $journal[2]['headers']['Authorization']);
    }

    /** 404 is the provider's honest "unknown movement" — null, never an amount-based guess. */
    public function testTheRefundResourceLookupForAnUnknownMovementIsNullOverTheRealTransport(): void
    {
        $this->launchServer('completed');

        $resource = $this->gateway()->refundResource('REFUND-HTTP-UNKNOWN-MOVEMENT');

        $this->assertNull($resource);

        $journal = $this->journal();

        // OAuth + the 404 resource GET.
        $this->assertCount(2, $journal);
        $this->assertSame('GET', $journal[1]['method']);
        $this->assertSame('/v2/payments/refunds/REFUND-HTTP-UNKNOWN-MOVEMENT', $journal[1]['path']);
    }

    // ----------------------------------------------------------------
    // P1-RF-02 follow-up — refund STATUS + the R6 drop-after-commit
    // posture over the REAL transport (mock server)
    // ----------------------------------------------------------------

    /** A scripted PENDING movement maps 'approved' end-to-end over the wire. */
    public function testAPendingRefundStatusMapsApprovedOverTheRealTransport(): void
    {
        $this->launchServer('completed', 'PENDING');

        $refundRef = 'RF-00000000000000000000P1';

        $posted = $this->gateway()->refund(new RefundGatewayRequest(
            'CAPTURE-HTTP-LANE',
            4500,
            'USD',
            'pending posture',
            $refundRef,
            RefundGatewayRequest::deriveProviderRequestId($refundRef),
        ));

        $this->assertSame('approved', $posted->status, 'PENDING is the in-flight movement — never a terminal guess.');
        $this->assertSame('PENDING', $posted->rawStatus);

        $resource = $this->gateway()->refundResource($posted->refundId);

        $this->assertNotNull($resource);
        $this->assertSame('approved', $resource->status);
        $this->assertSame('PENDING', $resource->rawStatus);
        $this->assertSame($refundRef, $resource->customId);
    }

    /** A scripted CANCELLED movement maps the definitive 'rejected'. */
    public function testACancelledRefundStatusMapsRejectedOverTheRealTransport(): void
    {
        $this->launchServer('completed', 'CANCELLED');

        $refundRef = 'RF-00000000000000000000C1';

        $posted = $this->gateway()->refund(new RefundGatewayRequest(
            'CAPTURE-HTTP-LANE',
            4500,
            'USD',
            'cancelled posture',
            $refundRef,
            RefundGatewayRequest::deriveProviderRequestId($refundRef),
        ));

        $this->assertSame('rejected', $posted->status);
        $this->assertSame('CANCELLED', $posted->rawStatus);
    }

    /** An UNKNOWN provider vocabulary is UNRESOLVED end-to-end — never a rejection guess. */
    public function testAnUnknownRefundStatusStaysUnresolvedOverTheRealTransport(): void
    {
        $this->launchServer('completed', 'SOME_FUTURE_STATE');

        $refundRef = 'RF-00000000000000000000U1';

        $posted = $this->gateway()->refund(new RefundGatewayRequest(
            'CAPTURE-HTTP-LANE',
            4500,
            'USD',
            'unknown posture',
            $refundRef,
            RefundGatewayRequest::deriveProviderRequestId($refundRef),
        ));

        $this->assertSame('unresolved', $posted->status, 'Unknown vocabulary never becomes a terminal verdict.');
        $this->assertSame('SOME_FUTURE_STATE', $posted->rawStatus);

        $resource = $this->gateway()->refundResource($posted->refundId);

        $this->assertNotNull($resource);
        $this->assertSame('unresolved', $resource->status);
        $this->assertSame('SOME_FUTURE_STATE', $resource->rawStatus);
    }

    /**
     * THE R6 protocol posture: the provider commits the movement then the
     * response is LOST (connection dropped after the server-side commit).
     * The replay with the SAME operation key answers the SAME movement —
     * one operation, one movement, no double refund — and the byte-level
     * journal proves both POSTs carried the identical PayPal-Request-Id
     * and an identical semantic body.
     */
    public function testADropAfterCommitReplayWithTheSameKeyAnswersTheSameMovement(): void
    {
        $this->launchServer('refund-drop', 'COMPLETED');

        $refundRef = 'RF-00000000000000000000R6';
        $request   = new RefundGatewayRequest(
            'CAPTURE-HTTP-LANE',
            4500,
            'USD',
            'ambiguous drop-after-commit',
            $refundRef,
            RefundGatewayRequest::deriveProviderRequestId($refundRef),
        );

        $gateway = $this->gateway();

        // The FIRST POST: the movement is committed server-side, the
        // response is dropped — the ambiguous outcome.
        try {
            $gateway->refund($request);
            $this->fail('The dropped response must surface as GatewayUnavailable.');
        } catch (GatewayUnavailable) {
            // the conservative ambiguous posture
        }

        // The REPLAY with the SAME key: the provider answers the SAME
        // committed movement.
        $replayed = $gateway->refund($request);

        $this->assertNotSame('', $replayed->refundId);
        $this->assertSame('processed', $replayed->status);

        $journal = $this->journal();

        // OAuth + the dropped POST + the replayed POST.
        $this->assertCount(3, $journal);

        $this->assertSame('POST', $journal[1]['method']);
        $this->assertSame('POST', $journal[2]['method']);
        $this->assertSame('/v2/payments/captures/CAPTURE-HTTP-LANE/refund', $journal[1]['path']);
        $this->assertSame('/v2/payments/captures/CAPTURE-HTTP-LANE/refund', $journal[2]['path']);

        // The byte-level identity: the SAME operation key + the SAME
        // semantic body on both attempts of the SAME operation.
        $this->assertSame('refund-' . $refundRef, $journal[1]['headers']['PayPal-Request-Id']);
        $this->assertSame('refund-' . $refundRef, $journal[2]['headers']['PayPal-Request-Id']);
        $this->assertSame($journal[1]['body'], $journal[2]['body'], 'The replayed request is byte-identical to the original.');

        // The resource lookup answers the SAME committed movement.
        $resource = $gateway->refundResource($replayed->refundId);
        $this->assertNotNull($resource);
        $this->assertSame($replayed->refundId, $resource->refundId);
        $this->assertSame($refundRef, $resource->customId);
        $this->assertSame('CAPTURE-HTTP-LANE', $resource->captureId);
        $this->assertSame('processed', $resource->status);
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
    private function launchServer(string $mode, string $refundStatus = 'COMPLETED'): void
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
            [PHP_BINARY, (string) $serverScript, (string) $this->port, $mode, $refundStatus],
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
        // P2-FIN-RR-11: the configured origin is the real sandbox HTTPS
        // origin; the decorator routes the actual socket call to the
        // loopback mock server without weakening the adapter's origin
        // contract (the cURL transport underneath is still real).
        $transport   = new LoopbackPayPalHttpTransport(
            new CurlPayPalHttpTransport(2, 5),
            'http://127.0.0.1:' . $this->port,
        );
        $environment = new PayPalEnvironment(
            'https://api-m.sandbox.paypal.com',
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
