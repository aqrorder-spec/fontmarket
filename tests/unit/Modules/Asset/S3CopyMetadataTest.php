<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Config\AssetRules;
use Modules\Asset\Infrastructure\Adapters\Storage\CopyObjectOptions;
use Modules\Asset\Infrastructure\Adapters\Storage\LocalFilesystemAdapter;
use Modules\Asset\Infrastructure\Adapters\Storage\MetadataDirective;
use Modules\Asset\Infrastructure\Adapters\Storage\S3SigV4Adapter;
use Modules\Asset\Infrastructure\Adapters\Storage\S3SigV4Signer;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterException;
use Tests\Support\Asset\S3FakeTransport;
use Tests\Support\TestCase;

/**
 * S3-M04 (work order §5; AST-S3-02): the METADATA-AWARE copy — the
 * promotion's CopyObject request carries the metadata replacement
 * directive plus the caller's validated metadata facts, and the SigV4
 * canonical request covers EXACTLY the headers that ride the wire
 * (SignedHeaders — T-S3-014).
 *
 * MOCK ONLY: the transport is scripted (request/response contracts);
 * live S3 verification is owner-side per
 * docs/audit/EXTERNAL-INTEGRATION-PLAN.md. The local lanes run the REAL
 * LocalFilesystemAdapter over a temp base dir.
 *
 * @covers AST-S3-02 (T-S3-012/T-S3-013/T-S3-014)
 */
final class S3CopyMetadataTest extends TestCase
{
    private const SOURCE_KEY = 'quarantine-staging/0123456789abcdefghijkL.woff2';

    private const TARGET_KEY = 'private-master/0123456789abcdefghijkX.woff2';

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

    public function testReplaceOptionsStampTheMetadataOnTheCopyRequest(): void
    {
        $this->transport->queueResponse(200, '');

        $this->adapter->copy(
            self::SOURCE_KEY,
            self::TARGET_KEY,
            CopyObjectOptions::replace(
                contentType: 'font/woff2',
                contentDisposition: AssetRules::FINAL_OBJECT_DISPOSITION,
                cacheControl: AssetRules::FINAL_OBJECT_CACHE_CONTROL,
            ),
        );

        $request = $this->transport->requests()[0];

        self::assertSame('PUT', $request['method'], 'A copy is a PUT against the target key.');

        // T-S3-012: the metadata replacement directive is on the wire.
        self::assertSame(
            'REPLACE',
            $request['headers']['x-amz-metadata-directive'] ?? null,
            'The x-amz-metadata-directive: REPLACE header rides the copy request.',
        );

        // T-S3-013: the validated MIME rides the copy (never the staging octet-stream).
        self::assertSame('font/woff2', $request['headers']['content-type'] ?? null);
        self::assertSame(AssetRules::FINAL_OBJECT_DISPOSITION, $request['headers']['content-disposition'] ?? null);
        self::assertSame(AssetRules::FINAL_OBJECT_CACHE_CONTROL, $request['headers']['cache-control'] ?? null);

        // The copy source still names the quarantine key (virtual-hosted form).
        self::assertSame(
            '/example-bucket/' . self::SOURCE_KEY,
            $request['headers']['x-amz-copy-source'] ?? null,
        );

        // The request targets the FRESH final key, not the source.
        self::assertStringContainsString('0123456789abcdefghijkX.woff2', $request['url']);
    }

    public function testTheSigV4CanonicalRequestCoversEveryMetadataHeaderOnTheWire(): void
    {
        $this->transport->queueResponse(200, '');

        $this->adapter->copy(
            self::SOURCE_KEY,
            self::TARGET_KEY,
            CopyObjectOptions::replace(
                contentType: 'font/woff2',
                contentDisposition: AssetRules::FINAL_OBJECT_DISPOSITION,
                cacheControl: AssetRules::FINAL_OBJECT_CACHE_CONTROL,
            ),
        );

        $authorization = $this->transport->requests()[0]['headers']['Authorization'] ?? '';

        self::assertStringContainsString('SignedHeaders=', $authorization, 'The Authorization header names its signed set.');

        // T-S3-014: the canonical request covers EXACTLY the headers on
        // the wire — every metadata header is inside the signed set, in
        // the signer's sorted canonical order.
        self::assertStringContainsString(
            'SignedHeaders=cache-control;content-disposition;content-type;host;'
            . 'x-amz-content-sha256;x-amz-copy-source;x-amz-date;x-amz-metadata-directive,',
            $authorization,
            'The SigV4 canonical request covers every metadata header sent on the wire.',
        );
    }

    public function testTheLegacyCallKeepsTheFrozenMetadataBlindContract(): void
    {
        $this->transport->queueResponse(200, '');

        $this->adapter->copy(self::SOURCE_KEY, self::TARGET_KEY);

        $request = $this->transport->requests()[0];

        // The options-less call is the FROZEN legacy contract: host +
        // copy-source only — no directive, no metadata headers (AWS COPY
        // semantics: the target inherits the source object's metadata).
        self::assertArrayNotHasKey('x-amz-metadata-directive', $request['headers']);
        self::assertArrayNotHasKey('content-type', $request['headers']);
        self::assertArrayNotHasKey('content-disposition', $request['headers']);
        self::assertArrayNotHasKey('cache-control', $request['headers']);

        $authorization = $request['headers']['Authorization'] ?? '';

        self::assertStringContainsString(
            'SignedHeaders=host;x-amz-content-sha256;x-amz-copy-source;x-amz-date,',
            $authorization,
            'The legacy signed set stays exactly the frozen four.',
        );
    }

    public function testPartialReplaceOptionsCarryOnlyTheSetMetadata(): void
    {
        $this->transport->queueResponse(200, '');

        $this->adapter->copy(
            self::SOURCE_KEY,
            self::TARGET_KEY,
            CopyObjectOptions::replace(contentType: 'font/otf'),
        );

        $request = $this->transport->requests()[0];

        self::assertSame('REPLACE', $request['headers']['x-amz-metadata-directive'] ?? null);
        self::assertSame('font/otf', $request['headers']['content-type'] ?? null);
        self::assertArrayNotHasKey('content-disposition', $request['headers'], 'Unset metadata facts never ride the wire.');
        self::assertArrayNotHasKey('cache-control', $request['headers']);
    }

    public function testTheDirectiveAloneIsALegalReplaceCall(): void
    {
        $this->transport->queueResponse(200, '');

        $this->adapter->copy(
            self::SOURCE_KEY,
            self::TARGET_KEY,
            new CopyObjectOptions(MetadataDirective::REPLACE),
        );

        $request = $this->transport->requests()[0];

        self::assertSame('REPLACE', $request['headers']['x-amz-metadata-directive'] ?? null);
        self::assertArrayNotHasKey('content-type', $request['headers']);
        self::assertArrayNotHasKey('content-disposition', $request['headers']);
        self::assertArrayNotHasKey('cache-control', $request['headers']);
    }

    public function testALocalCopyWithReplaceOptionsStaysByteIdentical(): void
    {
        $base = sys_get_temp_dir() . '/fm-s3m04-local-' . uniqid();
        $adapter = new LocalFilesystemAdapter($base);

        $bytes = "\x77\x4F\x32\x32 local-master-payload";

        $adapter->put(self::SOURCE_KEY, $bytes, 'application/octet-stream');

        // The local posture has no object-metadata store: the options are
        // ACCEPTED and the copy stays byte-identical (the DB version row
        // remains the metadata authority locally).
        $adapter->copy(
            self::SOURCE_KEY,
            self::TARGET_KEY,
            CopyObjectOptions::replace(
                contentType: 'font/woff2',
                contentDisposition: AssetRules::FINAL_OBJECT_DISPOSITION,
                cacheControl: AssetRules::FINAL_OBJECT_CACHE_CONTROL,
            ),
        );

        self::assertSame($bytes, $adapter->get(self::TARGET_KEY), 'The local REPLACE copy is byte-identical.');
        self::assertSame($bytes, $adapter->get(self::SOURCE_KEY), 'The source stays intact (STR-007).');

        foreach (glob($base . '/*/*') ?: [] as $path) {
            @unlink($path);
        }

        foreach (glob($base . '/*') ?: [] as $dir) {
            @rmdir($dir);
        }

        @rmdir($base);
    }

    public function testAFailingCopyAnswerStillFailsClosed(): void
    {
        $this->transport->queueResponse(500, '');

        try {
            $this->adapter->copy(
                self::SOURCE_KEY,
                self::TARGET_KEY,
                CopyObjectOptions::replace(contentType: 'font/woff2'),
            );
            self::fail('A 500 copy answer must fail closed.');
        } catch (StorageAdapterException $refused) {
            self::assertStringContainsString('S3 answered HTTP 500', $refused->getMessage());
        }
    }
}
