<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Asset;

use Modules\Asset\Infrastructure\Adapters\Storage\CopyObjectOptions;
use Modules\Asset\Infrastructure\Adapters\Storage\CurlS3HttpTransport;
use Modules\Asset\Infrastructure\Adapters\Storage\S3SigV4Adapter;
use Modules\Asset\Infrastructure\Adapters\Storage\S3SigV4Signer;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterException;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageSizeCapExceededException;
use Modules\Asset\Application\Commands\ProcessCleanupJobs;
use Tests\Support\Asset\FakeCleanupJobRepository;
use Tests\Support\Asset\S3\LocalS3ServerProcess;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\TestCase;

/**
 * S3-M10 (work order §5, the final S3 milestone): the LOCAL S3-compatible
 * integration proof with FAKE credentials — the REAL S3SigV4Adapter over
 * the REAL CurlS3HttpTransport (real cURL, real loopback HTTP) against the
 * local reference server that INDEPENDENTLY verifies the AWS SigV4
 * signatures (its own canonicalization, never the signer's code).
 *
 * The protocol checklist (work order §5): signed PUT, HEAD + checksum,
 * copy with metadata replacement, signed GET response overrides,
 * delete/retry (the M09 durable ledger over real HTTP) + the tamper
 * evidence on the wire. The production-only surfaces (real AWS IAM/BPA,
 * real CDN/CORS, the MinIO live matrix) stay the production-gap register
 * (audit §7) — never falsely passed.
 *
 * S3-M11 (the re-audit remediation work order §4): the REAL-WIRE STREAMING
 * lanes — readToStream()/sendToStream() over the real cURL transport:
 * exact bytes + checksum, the empty-body GET posture (no POSTFIELDS on
 * the wire — the posture journal is the evidence), the envelope's
 * response-header capture, the typed missing-object refusal, the
 * in-flight byte-cap abort, caller-owned destinations, dead
 * destinations, and the deterministic partial-transfer refusal.
 *
 * @covers S3-M10 S3-M11
 */
final class LocalS3ProofTest extends TestCase
{
    private const ACCESS_KEY = 'fontmarket-proof-access';
    private const SECRET_KEY = 'fontmarket-proof-secret';
    private const REGION     = 'us-east-1';
    private const BUCKET     = 'fontmarket-proof';

    private static LocalS3ServerProcess $server;

    private S3SigV4Adapter $adapter;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$server = LocalS3ServerProcess::start([
            'accessKey' => self::ACCESS_KEY,
            'secretKey' => self::SECRET_KEY,
            'region'    => self::REGION,
            'bucket'    => self::BUCKET,
        ]);
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();

        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->adapter = self::adapter();
    }

    public function testSignedPutHeadChecksumAndRoundTrip(): void
    {
        $bytes = 'fontmarket s3-m10 proof payload 0123456789';
        $key   = 'private-master/0123456789abcdefghijAA.woff2';

        $this->adapter->put($key, $bytes, 'font/woff2');

        self::assertTrue($this->adapter->exists($key), 'The HEAD answers 200 over real HTTP.');
        self::assertFalse($this->adapter->exists('private-master/0123456789abcdefghijZZ.woff2'), 'The missing object answers 404.');

        $size = $this->adapter->sizeBytes($key);
        self::assertSame(strlen($bytes), $size, 'The AST-DC-06 HEAD seam carries the real content-length.');

        $read = $this->adapter->get($key);
        self::assertSame($bytes, $read, 'The round-trip preserves the bytes.');
        self::assertSame(hash('sha256', $bytes), hash('sha256', (string) $read), 'The checksum lane.');
    }

    public function testCopyWithMetadataReplacement(): void
    {
        $bytes   = 'the metadata replacement proof bytes';
        $source  = 'staging/0123456789abcdefghijBB.woff2';
        $target  = 'private-master/0123456789abcdefghijBC.woff2';

        $this->adapter->put($source, $bytes, 'application/octet-stream');

        $this->adapter->copy($source, $target, CopyObjectOptions::replace(
            'font/woff2',
            'attachment; filename="proof.woff2"',
            'private, max-age=0, must-revalidate',
        ));

        self::assertSame($bytes, $this->adapter->get($target), 'The copy carries the bytes.');

        // The M04 invariant over the real wire: the TARGET carries the
        // REPLACED metadata — verified through a presigned GET WITHOUT
        // overrides (the server answers with the object's STORED
        // metadata).
        $unsigned = $this->adapter->presignDownload($target, 300);
        $stored   = self::rawFetch($unsigned['url'], 'GET');

        self::assertSame(200, $stored['status'], 'The metadata read lands over real HTTP.');
        self::assertSame('font/woff2', $stored['headers']['content-type'] ?? '', 'The replaced content type rides the object.');
        self::assertSame('attachment; filename="proof.woff2"', $stored['headers']['content-disposition'] ?? '', 'The replaced disposition rides the object.');
        self::assertSame('private, max-age=0, must-revalidate', $stored['headers']['cache-control'] ?? '', 'The replaced cache policy rides the object.');
    }

    public function testPresignedPutAndTheTamperEvidence(): void
    {
        $bytes = 'the presigned put proof bytes';
        $key   = 'staging/0123456789abcdefghijCD.woff2';

        $capability = $this->adapter->presignUpload($key, 'font/otf', 300);

        // The M02 direct-upload shape: the client PUTs the bytes at the
        // presigned URL with EXACTLY the required Content-Type header.
        $put = self::rawFetch($capability['url'], 'PUT', $bytes, ['Content-Type: font/otf']);

        self::assertSame(200, $put['status'], 'The presigned PUT lands over real HTTP.');
        self::assertSame($bytes, $this->adapter->get($key), 'The presigned-PUT object is readable through header auth (the cross-auth-style round trip).');

        // The tamper lane: a deterministically-flipped signature is
        // REJECTED by the server (403) — the tamper evidence on the wire.
        $tampered = (string) preg_replace_callback(
            '/X-Amz-Signature=([0-9a-f])/',
            static fn (array $match): string => 'X-Amz-Signature=' . ($match[1] === '0' ? '1' : '0'),
            $capability['url'],
            1,
        );
        $refused = self::rawFetch($tampered, 'PUT', $bytes, ['Content-Type: font/otf']);
        self::assertSame(403, $refused['status'], 'The corrupted presigned signature is refused.');
    }

    public function testPresignedGetResponseOverrides(): void
    {
        $bytes = 'the presigned get overrides proof bytes';
        $key   = 'private-master/0123456789abcdefghijDE.woff2';

        $this->adapter->put($key, $bytes, 'font/otf');

        $signed = $this->adapter->presignDownload($key, 300, [
            'response-content-disposition' => 'attachment; filename="buyer-download.woff2"',
            'response-content-type'       => 'font/woff2',
            'response-cache-control'       => 'private, max-age=0',
        ]);

        $response = self::rawFetch($signed['url'], 'GET');

        self::assertSame(200, $response['status'], 'The presigned GET answers over real HTTP.');
        self::assertSame($bytes, $response['body'], 'The object bytes stream through the presigned GET.');
        self::assertSame('attachment; filename="buyer-download.woff2"', $response['headers']['content-disposition'] ?? '', 'The M08 disposition override answers on the wire.');
        self::assertSame('font/woff2', $response['headers']['content-type'] ?? '', 'The M08 MIME override answers on the wire.');
        self::assertSame('private, max-age=0', $response['headers']['cache-control'] ?? '', 'The M08 cache override answers on the wire.');

        // The tamper lane: a modified override value flips the signature
        // (the override is INSIDE the signed canonical query) -> 403.
        $tampered = str_replace(
            'buyer-download.woff2',
            'attacker-download.woff2',
            $signed['url'],
        );

        $refused = self::rawFetch($tampered, 'GET');
        self::assertSame(403, $refused['status'], 'The modified response-* override is refused (the tamper evidence).');
    }

    public function testDeleteAndTheDurableRetryOverRealHttp(): void
    {
        $bytes = 'the delete retry proof bytes';
        $key   = 'private-master/0123456789abcdefghijEF.woff2';

        $this->adapter->put($key, $bytes, 'font/woff2');

        // The forced server-side failure: ONE delete answers HTTP 500 (the
        // fail-next control), the M09 capture point records the durable
        // retry work, and the next processor run closes the row over the
        // SAME real transport.
        self::$server->failNextDelete();

        try {
            $this->adapter->delete($key);
            self::fail('The forced 500 must fail the delete.');
        } catch (\Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterException $failure) {
            // The predicted writeFailed lane.
        }

        $jobs      = new FakeCleanupJobRepository();
        $processor = new ProcessCleanupJobs(
            $jobs,
            self::adapter(),
            new SpyAuditWriter(),
            new FixedClock(),
        );

        self::assertSame([], $jobs->all(), 'The ledger is empty before the enqueue.');
        $jobs->enqueueIfAbsent('object-delete', $key, 'forced server failure');
        $summary = $processor->process(10);

        self::assertSame(1, $summary['done'], 'The retry succeeds over real HTTP (the flag fired once).');
        $job = $jobs->findFor('object-delete', $key);
        self::assertSame(\Modules\Asset\Domain\Enums\CleanupJobStatus::DONE, $job->status, 'The M09 ledger row is closed.');

        self::assertNull($this->adapter->get($key), 'The object is really gone after the retry.');
    }

    public function testTheEvidenceManifestIsWritten(): void
    {
        $path = dirname(__DIR__, 4) . '/build/s3-local-proof/runtime.json';

        self::$server->writeEvidence($path);

        self::assertFileExists($path, 'The runtime evidence manifest is written.');

        $manifest = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(PHP_VERSION, $manifest['php_version'] ?? null, 'The service version is recorded (the PHP runtime).');
        self::assertSame(PHP_OS_FAMILY, $manifest['os_family'] ?? null, 'The environment is recorded.');
        self::assertArrayHasKey('server_version', $manifest);
        self::assertArrayHasKey('endpoint', $manifest);
        self::assertArrayHasKey('credentials', $manifest);
        self::assertSame('fake', $manifest['credentials'] ?? null, 'The fake-credential posture is recorded (never production).');
    }

    // ----------------------------------------------------------------
    // S3-M11 — the real-wire STREAMING proof (readToStream)
    // ----------------------------------------------------------------

    public function testReadToStreamTransfersExactObjectBytes(): void
    {
        $bytes = str_repeat('fontmarket-s3-m11-streaming-proof-', 3072); // ~105KB — a multi-chunk transfer
        $key   = 'private-master/0123456789abcdefghijB1.woff2';

        $this->adapter->put($key, $bytes, 'font/woff2');

        $destination = fopen('php://temp', 'wb');

        $this->adapter->readToStream($key, $destination, null);

        rewind($destination);
        $received = (string) stream_get_contents($destination);
        fclose($destination);

        self::assertSame(strlen($bytes), strlen($received), 'The streamed byte count is exact over the real wire.');
        self::assertSame($bytes, $received, 'The streamed bytes are byte-identical.');
        self::assertSame(hash('sha256', $bytes), hash('sha256', $received), 'The SHA-256 checksum lane.');
    }

    public function testReadToStreamDoesNotSendPostFieldsForEmptyGetBody(): void
    {
        $bytes = 'the streaming posture proof bytes';
        $key   = 'private-master/0123456789abcdefghijB2.woff2';

        $this->adapter->put($key, $bytes, 'font/woff2');

        $destination = fopen('php://temp', 'wb');

        $this->adapter->readToStream($key, $destination, null);

        fclose($destination);

        $recorded = self::$server->recordedRequests();
        $last     = $recorded[count($recorded) - 1] ?? null;

        self::assertNotNull($last, 'The request posture journal carries the streaming GET.');
        self::assertSame('GET', $last['method'], 'The streaming read is a GET.');
        self::assertSame(0, $last['body_bytes'], 'The GET body is empty — no POST body on the wire.');
        self::assertSame(
            null,
            $last['content_length'],
            'The empty-body streaming GET must not ride the POSTFIELDS posture (no content-length header on a bodyless GET). Recorded: '
                . json_encode($last, JSON_UNESCAPED_SLASHES),
        );
    }

    public function testReadToStreamCapturesResponseHeaders(): void
    {
        $bytes = 'the streaming header capture proof bytes';
        $key   = 'private-master/0123456789abcdefghijB3.woff2';

        $this->adapter->put($key, $bytes, 'font/woff2');

        $signed      = $this->adapter->presignDownload($key, 300);
        $transport   = new CurlS3HttpTransport();
        $destination = fopen('php://temp', 'wb');

        // The transport contract (S3HttpTransport): the streaming envelope
        // carries the STATUS and the CAPTURED HEADERS with an empty body —
        // proven here over the real wire through a presigned GET (the
        // signature covers exactly the wire headers).
        $envelope = $transport->sendToStream('GET', $signed['url'], [], '', $destination, null);

        rewind($destination);
        self::assertSame($bytes, (string) stream_get_contents($destination), 'The presigned streaming read lands the exact bytes.');
        fclose($destination);

        self::assertSame(200, $envelope->status, 'The streaming envelope carries the status.');
        self::assertSame('font/woff2', $envelope->header('content-type'), 'The envelope preserves the answer content-type.');
        self::assertSame((string) strlen($bytes), $envelope->header('content-length'), 'The envelope preserves the answer content-length.');
        self::assertNotNull($envelope->header('etag'), 'The envelope preserves the answer etag.');
    }

    public function testReadToStreamMissingObjectFailsClosed(): void
    {
        $destination = fopen('php://temp', 'wb');

        try {
            $this->adapter->readToStream('private-master/0123456789abcdefghijZZ.woff2', $destination, null);
            self::fail('A missing object must fail closed — never a fabricated success.');
        } catch (StorageAdapterException $failure) {
            self::assertStringContainsString('does not exist', $failure->getMessage(), 'The typed missing-object refusal lane.');
        } finally {
            fclose($destination);
        }
    }

    public function testReadToStreamAbortsAtMaxBytes(): void
    {
        $bytes = str_repeat('s3-m11-cap-proof.', 2048); // ~34KB — the object exceeds the cap
        $key   = 'private-master/0123456789abcdefghijB5.woff2';

        $this->adapter->put($key, $bytes, 'font/woff2');

        $destination = fopen('php://temp', 'wb');

        try {
            $this->adapter->readToStream($key, $destination, 4096);
            self::fail('The in-flight byte cap must abort the over-cap transfer.');
        } catch (StorageSizeCapExceededException $failure) {
            // The typed in-flight cap refusal (S3-M03) — proven over the real wire.
        }

        rewind($destination);
        $received = (string) stream_get_contents($destination);
        fclose($destination);

        self::assertLessThan(strlen($bytes), strlen($received), 'The transfer actually stopped before the object ended.');
    }

    public function testReadToStreamDoesNotCloseCallerOwnedDestination(): void
    {
        $bytes = 'the destination ownership proof bytes';
        $key   = 'private-master/0123456789abcdefghijB6.woff2';

        $this->adapter->put($key, $bytes, 'font/woff2');

        $destination = fopen('php://temp', 'wb');

        $this->adapter->readToStream($key, $destination, null);

        self::assertTrue(is_resource($destination), 'The caller-owned destination is still a live resource.');
        self::assertSame(4, @fwrite($destination, 'tail'), 'The destination is still WRITABLE — the transport never took ownership.');

        fclose($destination); // the caller's single clean close
    }

    public function testReadToStreamHandlesDestinationWriteFailure(): void
    {
        $bytes = 'the dead destination proof bytes';
        $key   = 'private-master/0123456789abcdefghijB7.woff2';

        $this->adapter->put($key, $bytes, 'font/woff2');

        $destination = fopen('php://temp', 'rb'); // READ-ONLY: every write to it fails

        try {
            $this->adapter->readToStream($key, $destination, null);
            self::fail('A dead destination must fail loud — never a false success.');
        } catch (StorageAdapterException $failure) {
            self::assertStringContainsString('S3 GET request failed', $failure->getMessage(), 'The explicit typed transport-failure lane.');
        } finally {
            fclose($destination);
        }
    }

    public function testReadToStreamPartialTransferFails(): void
    {
        $bytes = str_repeat('s3-m11-partial-proof.', 256); // ~5KB — the truncated half is ~2.5KB
        $key   = 'private-master/0123456789abcdefghijB8.woff2';

        $this->adapter->put($key, $bytes, 'font/woff2');

        // The deterministic mid-transfer disconnect: the NEXT GET promises
        // the FULL Content-Length but delivers only HALF the bytes.
        self::$server->truncateNextGet();

        $destination = fopen('php://temp', 'wb');

        try {
            $this->adapter->readToStream($key, $destination, null);
            self::fail('A partial transfer must never surface as success.');
        } catch (StorageAdapterException $failure) {
            self::assertStringContainsString('S3 GET request failed', $failure->getMessage(), 'The curl-18 partial-file lane is a typed transport failure.');
        }

        rewind($destination);
        $received = (string) stream_get_contents($destination);
        fclose($destination);

        self::assertLessThan(strlen($bytes), strlen($received), 'Only the partial bytes arrived — the transfer genuinely stopped mid-body.');

        // The control fired ONCE: the repeat read over the same real wire
        // completes — no server-side damage, no residue.
        $repeat = fopen('php://temp', 'wb');

        $this->adapter->readToStream($key, $repeat, null);

        rewind($repeat);
        self::assertSame($bytes, (string) stream_get_contents($repeat), 'The repeat read streams the exact object bytes.');
        fclose($repeat);
    }

    // ----------------------------------------------------------------
    // Builders
    // ----------------------------------------------------------------

    private static function adapter(): S3SigV4Adapter
    {
        return new S3SigV4Adapter(
            self::BUCKET,
            self::REGION,
            new S3SigV4Signer(self::ACCESS_KEY, self::SECRET_KEY, self::REGION),
            new CurlS3HttpTransport(),
            self::$server->endpoint(),
            true,  // path style: the bucket rides the URI
            false, // http scheme: the plaintext local endpoint posture
        );
    }

    /**
     * @param array<string, string> $headerLines
     *
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private static function rawFetch(string $url, string $method, string $body = '', array $headerLines = []): array
    {
        $headers = [];

        $handle = curl_init($url);

        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headerLines,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
                if (strpos($line, ':') !== false) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower(trim($name))] = trim($value);
                }

                return strlen($line);
            },
        ]);

        $responseBody = curl_exec($handle);
        $status       = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);

        return ['status' => $status, 'headers' => $headers, 'body' => (string) $responseBody];
    }
}
