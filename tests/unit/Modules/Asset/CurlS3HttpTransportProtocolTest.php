<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Infrastructure\Adapters\Storage\CurlS3HttpTransport;
use Modules\Asset\Infrastructure\Adapters\Storage\S3TransportFailure;
use Tests\Support\TestCase;

/**
 * AST-DC-05 (batch C) — the transport HONORS the explicitly-configured
 * scheme. The old transport pinned CURLPROTO_HTTPS while the adapter's
 * fromEnvironment() derived an http:// scheme from asset.s3.useHttp=true —
 every request then died in a cryptic curl protocol error.
 *
 * The proof is behavioral and network-free in its assertions: pointing the
 * REAL cURL transport at an http:// URL on a refused local port must fail
 * as a CONNECTION failure (the request was attempted over HTTP), never as
 * an unsupported-protocol rejection (the old posture).
 *
 * @covers STR-003 (ADR-0022 S3-compatible gateway lane)
 */
final class CurlS3HttpTransportProtocolTest extends TestCase
{
    public function testAnHttpSchemeRequestIsAttemptedNotProtocolRefused(): void
    {
        $transport = new CurlS3HttpTransport(connectTimeout: 1, readTimeout: 1);

        try {
            $transport->send('GET', 'http://127.0.0.1:1/signed-asset-probe', ['host' => '127.0.0.1:1'], '');
            self::fail('A refused local endpoint must surface as a transport failure.');
        } catch (S3TransportFailure $failure) {
            self::assertStringContainsString(
                'Failed to connect',
                $failure->getMessage(),
                'curl ATTEMPTED the http:// connect (a connection error, not a protocol refusal).',
            );
            self::assertStringNotContainsString('Protocol', $failure->getMessage(), 'The old CURLPROTO_HTTPS pin refused the http scheme before any connect.');
        }
    }

    public function testTheResponseHeaderCaptureFeedsTheEnvelope(): void
    {
        // Headers capture is exercised end-to-end by the adapter lanes over
        // the scripted transport; here the envelope's header() accessor is
        // pinned so the transport DTO contract stays stable.
        $response = new \Modules\Asset\Infrastructure\Adapters\Storage\S3HttpResponse(
            200,
            '',
            ['Content-Length' => '42', 'x-amz-request-id' => 'abc'],
        );

        self::assertSame('42', $response->header('content-length'));
        self::assertSame('abc', $response->header('x-amz-request-id'));
        self::assertNull($response->header('content-type'));
        self::assertTrue($response->ok());
    }
}
