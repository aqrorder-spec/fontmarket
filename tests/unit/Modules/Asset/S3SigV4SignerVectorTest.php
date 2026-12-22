<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Asset;

use Modules\Asset\Infrastructure\Adapters\Storage\S3SigV4Signer;
use Tests\Support\TestCase;

/**
 * SigV4 signer correctness vectors (ADR-0022).
 *
 * The expected values were computed by an INDEPENDENT Python
 * implementation of the AWS SigV4 specification
 * (scripts/gen_sigv4_vectors.py, session 15) — two independent
 * implementations agreeing on the exact signature hex is the
 * cross-implementation correctness evidence for the signer (plus
 * the empty-payload SHA-256 constant below, which is the universal
 * SHA-256("") value).
 *
 * Vector fixture (classic AWS test credentials):
 *   accessKeyId  AKIDEXAMPLE
 *   secret       wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY
 *   region       us-east-1   service s3
 *   amzDate      20130524T000000Z
 *   payload      "test bytes" (PUT /test-object.bin)
 *
 * @covers STR-003 (ADR-0022 signer)
 */
final class S3SigV4SignerVectorTest extends TestCase
{
    private const EXPECTED_PAYLOAD_SHA = '4be66ea6f5222861df37e88d4635bffb99e183435f79fba13055b835b5dc420b';

    private const EXPECTED_PUT_SIGNATURE = 'bc8a0b4664c2348a8c890f5ca5575d87e131b1bd7ba4b23e6dacef71d09e8ae9';

    private const EXPECTED_PRESIGNED_SIGNATURE = 'bf989af5e82af987486e6c6fa1faf276e17562a3b04eeafab63391ebd0e982b0';

    private S3SigV4Signer $signer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->signer = new S3SigV4Signer(
            'AKIDEXAMPLE',
            'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
            'us-east-1',
        );
    }

    public function testEmptyPayloadHashIsTheUniversalSha256OfNothing(): void
    {
        $this->assertSame(
            'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
            $this->signer->emptyPayloadHash(),
        );
    }

    public function testPayloadHashMatchesTheVector(): void
    {
        $this->assertSame(self::EXPECTED_PAYLOAD_SHA, $this->signer->hash('test bytes'));
    }

    public function testHeaderAuthorizationSignatureMatchesThePythonVector(): void
    {
        $headers = $this->signer->authorizationHeaders(
            'PUT',
            '/test-object.bin',
            [
                'host'         => 'examplebucket.s3.amazonaws.com',
                'content-type' => 'application/octet-stream',
            ],
            self::EXPECTED_PAYLOAD_SHA,
            '20130524T000000Z',
        );

        $this->assertSame('20130524T000000Z', $headers['x-amz-date']);
        $this->assertSame(self::EXPECTED_PAYLOAD_SHA, $headers['x-amz-content-sha256']);

        $authorization = $headers['Authorization'];

        $this->assertStringStartsWith('AWS4-HMAC-SHA256 ', $authorization);
        $this->assertStringContainsString(
            'Credential=AKIDEXAMPLE/20130524/us-east-1/s3/aws4_request',
            $authorization,
        );
        $this->assertStringContainsString(
            'SignedHeaders=content-type;host;x-amz-content-sha256;x-amz-date',
            $authorization,
        );
        $this->assertStringEndsWith('Signature=' . self::EXPECTED_PUT_SIGNATURE, $authorization);
    }

    public function testPresignedGetSignatureMatchesThePythonVector(): void
    {
        $url = $this->signer->presignedUrl(
            'https',
            'examplebucket.s3.amazonaws.com',
            '/test-object.bin',
            'GET',
            300,
            '20130524T000000Z',
        );

        $this->assertStringStartsWith(
            'https://examplebucket.s3.amazonaws.com/test-object.bin?',
            $url,
        );
        $this->assertStringContainsString('X-Amz-Algorithm=AWS4-HMAC-SHA256', $url);
        $this->assertStringContainsString(
            'X-Amz-Credential=AKIDEXAMPLE%2F20130524%2Fus-east-1%2Fs3%2Faws4_request',
            $url,
        );
        $this->assertStringContainsString('X-Amz-Date=20130524T000000Z', $url);
        $this->assertStringContainsString('X-Amz-Expires=300', $url);
        $this->assertStringContainsString('X-Amz-SignedHeaders=host', $url);
        $this->assertStringEndsWith('X-Amz-Signature=' . self::EXPECTED_PRESIGNED_SIGNATURE, $url);
    }
}
