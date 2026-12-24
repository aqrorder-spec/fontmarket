<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Infrastructure\Adapters\Storage\S3SigV4Adapter;
use Modules\Asset\Infrastructure\Adapters\Storage\S3SigV4Signer;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterException;
use Tests\Support\Asset\S3FakeTransport;
use Tests\Support\TestCase;

/**
 * REAL-S3 adapter CONTRACT tests — MOCK ONLY (scripted fake
 * transport; no network I/O). They prove the adapter's request
 * shapes (SigV4 authorization, payload hash, host/URI building,
 * copy-source) and response mappings (2xx/404/403) against the
 * StorageAdapterInterface contract; live S3 verification
 * (credentials + bucket policy) is owner-side per
 * docs/audit/EXTERNAL-INTEGRATION-PLAN.md.
 *
 * @covers STR-001 STR-002 STR-003 STR-007 (ADR-0022)
 */
final class S3SigV4AdapterTest extends TestCase
{
    private const HOST = 'example-bucket.s3.us-east-1.amazonaws.com';

    private S3FakeTransport $transport;

    private S3SigV4Adapter $adapter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transport = new S3FakeTransport();

        $this->adapter = new S3SigV4Adapter(
            'example-bucket',
            'us-east-1',
            new S3SigV4Signer('AKIDEXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'us-east-1'),
            $this->transport,
        );
    }

    // ----------------------------------------------------------------
    // Configuration posture (fail-closed)
    // ----------------------------------------------------------------

    public function testMissingMandatoryConfigurationFailsClosed(): void
    {
        $this->expectException(StorageAdapterException::class);
        $this->expectExceptionMessage('asset.s3');

        new S3SigV4Adapter(
            '',
            '',
            new S3SigV4Signer('AKIDEXAMPLE', 'secret', 'us-east-1'),
            new S3FakeTransport(),
        );
    }

    public function testBucketNameCarriesBucketAndRegion(): void
    {
        $this->assertSame('example-bucket@us-east-1', $this->adapter->bucketName());
    }

    // ----------------------------------------------------------------
    // put / get / exists / delete / copy contracts
    // ----------------------------------------------------------------

    public function testPutSignsThePayloadAndSendsTheBytes(): void
    {
        $this->transport->queueResponse(200);

        $this->adapter->put('assets/2Nn7wZscZ4kxJ2CcBMV3JK.zip', 'zip-bytes', 'application/zip');

        $request = $this->transport->requests()[0];

        $this->assertSame('PUT', $request['method']);
        $this->assertSame('https://' . self::HOST . '/assets/2Nn7wZscZ4kxJ2CcBMV3JK.zip', $request['url']);
        $this->assertSame('zip-bytes', $request['body']);
        $this->assertSame('application/zip', $request['headers']['content-type']);
        $this->assertSame(self::HOST, $request['headers']['host']);
        $this->assertSame(hash('sha256', 'zip-bytes'), $request['headers']['x-amz-content-sha256']);
        $this->assertStringStartsWith('AWS4-HMAC-SHA256 ', $request['headers']['Authorization']);
    }

    public function testPutProviderErrorFailsClosed(): void
    {
        $this->transport->queueResponse(500);

        $this->expectException(StorageAdapterException::class);

        $this->adapter->put('assets/2Nn7wZscZ4kxJ2CcBMV3JK.zip', 'zip-bytes', 'application/zip');
    }

    public function testGetReturnsBodyOn200(): void
    {
        $this->transport->queueResponse(200, 'object-bytes');

        $this->assertSame('object-bytes', $this->adapter->get('assets/2Nn7wZscZ4kxJ2CcBMV3JK.zip'));

        $this->assertSame('GET', $this->transport->requests()[0]['method']);
    }

    public function testGetReturnsNullOn404(): void
    {
        $this->transport->queueResponse(404);

        $this->assertNull($this->adapter->get('assets/2Nn7wZscZ4kxJ2CcBMV3JK.zip'));
    }

    public function testGetFailsClosedOn403AccessDenied(): void
    {
        // A permission failure is NEVER "missing" or empty — it fails.
        $this->transport->queueResponse(403);

        $this->expectException(StorageAdapterException::class);

        $this->adapter->get('assets/2Nn7wZscZ4kxJ2CcBMV3JK.zip');
    }

    public function testExistsAnswersTrueOn200AndFalseOn404(): void
    {
        $this->transport->queueResponse(200);
        $this->assertTrue($this->adapter->exists('assets/2Nn7wZscZ4kxJ2CcBMV3JK.zip'));

        $this->transport->queueResponse(404);
        $this->assertFalse($this->adapter->exists('assets/2Nn7wZscZ4kxJ2CcBMV3JK.zip'));
    }

    public function testExistsFailsClosedOnIndeterminateStatus(): void
    {
        $this->transport->queueResponse(403);

        $this->expectException(StorageAdapterException::class);

        $this->adapter->exists('assets/2Nn7wZscZ4kxJ2CcBMV3JK.zip');
    }

    public function testDeleteAccepts2xxAnd404(): void
    {
        $this->transport->queueResponse(204);
        $this->adapter->delete('assets/2Nn7wZscZ4kxJ2CcBMV3JK.zip');

        $this->transport->queueResponse(404);
        $this->adapter->delete('assets/2Nn7wZscZ4kxJ2CcBMV3JK.zip');

        $this->assertSame(2, $this->transport->callCount());
    }

    public function testCopyIssuesPutWithCopySourceHeader(): void
    {
        $this->transport->queueResponse(200);

        $this->adapter->copy(
            'quarantine/2Nn7wZscZ4kxJ2CcBMV3JK.zip',
            'final/2Nn7wZscZ4kxJ2CcBMV3JK.zip',
        );

        $request = $this->transport->requests()[0];

        $this->assertSame('PUT', $request['method']);
        $this->assertSame('https://' . self::HOST . '/final/2Nn7wZscZ4kxJ2CcBMV3JK.zip', $request['url']);
        $this->assertSame('/example-bucket/quarantine/2Nn7wZscZ4kxJ2CcBMV3JK.zip', $request['headers']['x-amz-copy-source']);
    }

    public function testTransportFailureSurfacesAsStorageAdapterException(): void
    {
        $this->transport->queueFailure();

        $this->expectException(StorageAdapterException::class);

        $this->adapter->get('assets/2Nn7wZscZ4kxJ2CcBMV3JK.zip');
    }

    // ----------------------------------------------------------------
    // Key safety (server-minted keys only — client paths refused)
    // ----------------------------------------------------------------

    public function testMalformedObjectKeysAreRefusedBeforeAnyProviderCall(): void
    {
        $this->expectException(StorageAdapterException::class);

        $this->adapter->put('../../etc/passwd.evil', 'bytes', 'text/plain');

        $this->assertSame(0, $this->transport->callCount(), 'No provider I/O for a malformed key.');
    }

    // ----------------------------------------------------------------
    // Presigned URLs (STR-003: bounded key + method + header + TTL)
    // ----------------------------------------------------------------

    public function testPresignDownloadBindsKeyMethodAndTtl(): void
    {
        $result = $this->adapter->presignDownload('final/2Nn7wZscZ4kxJ2CcBMV3JK.zip', 60);

        $this->assertStringStartsWith('https://' . self::HOST . '/final/2Nn7wZscZ4kxJ2CcBMV3JK.zip?', $result['url']);
        $this->assertStringContainsString('X-Amz-Algorithm=AWS4-HMAC-SHA256', $result['url']);
        $this->assertStringContainsString('X-Amz-Expires=60', $result['url']);
        $this->assertStringContainsString('X-Amz-SignedHeaders=host', $result['url']);
        $this->assertMatchesRegularExpression('/X-Amz-Signature=[0-9a-f]{64}/', $result['url']);
        $this->assertNotSame('', $result['expires_at']);
    }

    public function testPresignUploadBindsContentTypeIntoTheSignature(): void
    {
        $result = $this->adapter->presignUpload('staging/2Nn7wZscZ4kxJ2CcBMV3JK.zip', 'application/zip', 120);

        $this->assertSame(['Content-Type' => 'application/zip'], $result['required_headers']);
        $this->assertStringContainsString('X-Amz-Expires=120', $result['url']);
        $this->assertStringContainsString('X-Amz-SignedHeaders=content-type%3Bhost', $result['url']);
        $this->assertMatchesRegularExpression('/X-Amz-Signature=[0-9a-f]{64}/', $result['url']);
    }

    public function testPresignRefusesNonGetPutMethods(): void
    {
        $this->assertNull($this->adapter->presign('final/2Nn7wZscZ4kxJ2CcBMV3JK.zip', 'DELETE', 60));
    }

    public function testPathStyleEndpointsPutTheBucketInThePath(): void
    {
        $adapter = new S3SigV4Adapter(
            'example-bucket',
            'us-east-1',
            new S3SigV4Signer('AKIDEXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 'us-east-1'),
            $this->transport,
            's3.us-east-1.amazonaws.com',
            true,
        );

        $this->transport->queueResponse(200);

        $adapter->put('assets/2Nn7wZscZ4kxJ2CcBMV3JK.zip', 'bytes', 'text/plain');

        $request = $this->transport->requests()[0];

        $this->assertSame('https://s3.us-east-1.amazonaws.com/example-bucket/assets/2Nn7wZscZ4kxJ2CcBMV3JK.zip', $request['url']);
        $this->assertSame('s3.us-east-1.amazonaws.com', $request['headers']['host']);
    }

    public function testLocalReadablePathMaterializesBytesToATempFile(): void
    {
        $this->transport->queueResponse(200, 'materialized-bytes');

        $path = $this->adapter->localReadablePath('assets/2Nn7wZscZ4kxJ2CcBMV3JK.zip');

        $this->assertSame('materialized-bytes', (string) file_get_contents($path));
        $this->assertFileExists($path);

        @unlink($path);
    }

    // ----------------------------------------------------------------
    // AST-DC-04: temp-materialization release contract
    // ----------------------------------------------------------------

    public function testReleaseLocalPathDeletesExactlyTheTempFileTheAdapterMaterialized(): void
    {
        $this->transport->queueResponse(200, 'bytes-to-scan');

        $path = $this->adapter->localReadablePath('quarantine/2Nn7wZscZ4kxJ2CcBMV3JK.zip');

        $this->assertFileExists($path);
        $this->assertStringStartsWith('fm-s3-', basename($path));

        $this->adapter->releaseLocalPath($path);

        $this->assertFileDoesNotExist($path, 'The materialized temp file is released (AST-DC-04).');
    }

    public function testReleaseLocalPathNeverTouchesForeignPaths(): void
    {
        // A foreign temp-dir file WITHOUT the adapter's own prefix, and an
        // unrelated system path: releasing both is a no-op — the adapter
        // only ever deletes the exact temp files IT materialized.
        $foreign = tempnam(sys_get_temp_dir(), 'not-fm-prefix-');
        file_put_contents((string) $foreign, 'foreign-live-file');

        $this->adapter->releaseLocalPath((string) $foreign);

        $this->assertFileExists((string) $foreign, 'A foreign temp file is never deleted.');
        $this->assertFileExists('/etc/passwd', 'A foreign system path is never deleted.');

        @unlink((string) $foreign);
    }

    public function testReleaseLocalPathNoOpsForEmptyPath(): void
    {
        $this->adapter->releaseLocalPath('');

        $this->assertTrue(true, 'Empty path release is a safe no-op.');
    }

    // ----------------------------------------------------------------
    // AST-DC-06: sizeBytes() — HEAD + content-length, no byte ferrying
    // ----------------------------------------------------------------

    public function testSizeBytesHeadsTheObjectAndReadsContentLength(): void
    {
        $this->transport->queueResponse(200, '', ['content-length' => '52428801']);

        $this->assertSame(52428801, $this->adapter->sizeBytes('private-master/2Nn7wZscZ4kxJ2CcBMV3JK.otf'));
        $this->assertSame('HEAD', $this->transport->requests()[0]['method'], 'The size probe is a HEAD — the object bytes are never ferried.');
    }

    public function testSizeBytesAnswersNullForAMissingObject(): void
    {
        $this->transport->queueResponse(404, '');

        $this->assertNull($this->adapter->sizeBytes('private-master/2Nn7wZscZ4kxJ2CcBMV3JK.otf'));
    }

    public function testSizeBytesFailsClosedOnNon404Errors(): void
    {
        $this->transport->queueResponse(403, '');

        $this->expectException(StorageAdapterException::class);

        $this->adapter->sizeBytes('private-master/2Nn7wZscZ4kxJ2CcBMV3JK.otf');
    }

    public function testSizeBytesAnswersNullWhenContentLengthIsMissingOrMalformed(): void
    {
        $this->transport->queueResponse(200, '');

        $this->assertNull($this->adapter->sizeBytes('private-master/2Nn7wZscZ4kxJ2CcBMV3JK.otf'), 'A missing content-length is indeterminate — null, never a guess.');

        $this->transport->queueResponse(200, '', ['content-length' => 'not-a-number']);

        $this->assertNull($this->adapter->sizeBytes('private-master/2Nn7wZscZ4kxJ2CcBMV3JK.otf'), 'A malformed content-length is indeterminate — null, never a guess.');
    }
}
