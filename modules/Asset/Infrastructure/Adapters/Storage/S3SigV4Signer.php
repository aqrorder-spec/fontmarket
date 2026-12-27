<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Storage;

/**
 * AWS Signature Version 4 signer (pure PHP, no AWS SDK — ADR-0022,
 * owner decision 2026-12-22: AWS S3; the composer.json stays untouched).
 *
 * Implements the documented SigV4 algorithm exactly (RFC/draft:
 * canonical request -> string-to-sign -> derived signing key -> HMAC
 * signature) for BOTH auth styles the S3 REST API accepts:
 *   - Authorization header (all server-side operations: PUT/GET/HEAD/
 *     DELETE/COPY);
 *   - query-string auth X-Amz-* (presigned GET/PUT URLs, bounded TTL).
 *
 * Correctness evidence: cross-implementation vector check — the
 * canonical request, string-to-sign, and signature hex are asserted
 * against values computed by an INDEPENDENT Python implementation of
 * the same spec (scripts/gen_sigv4_vectors.py, session 15) plus the
 * empty-payload SHA-256 constant; see S3SigV4SignerVectorTest.
 */
final class S3SigV4Signer
{
    public const ALGORITHM = 'AWS4-HMAC-SHA256';

    private const EMPTY_PAYLOAD_SHA256 = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    /** @param array<string, string> $extraHeaders unsigned-by-default extra headers (e.g. x-amz-copy-source) */
    public function __construct(
        private readonly string $accessKeyId,
        private readonly string $secretAccessKey,
        private readonly string $region,
        private readonly string $service = 's3',
    ) {
    }

    /**
     * Authorization-header signing for a server-side operation.
     *
     * @param array<string, string> $headers request headers (MUST include Host); x-amz-date and x-amz-content-sha256 are added to the SIGNED set automatically
     *
     * @return array<string, string> headers to ADD (x-amz-date, x-amz-content-sha256, Authorization)
     */
    public function authorizationHeaders(
        string $method,
        string $uri,
        array $headers,
        string $payloadSha256Hex,
        string $amzDate,
    ): array {
        $headers['x-amz-content-sha256'] = $payloadSha256Hex;
        $headers['x-amz-date']           = $amzDate;
        $signed = $this->canonicalHeaders($headers);
        $signedHeaders = implode(';', array_keys($signed));

        $canonicalRequest = $method . "\n" . $uri . "\n" . '' . "\n"
            . $this->canonicalHeadersString($signed)
            . $signedHeaders . "\n" . $payloadSha256Hex;

        $signature = $this->signature($canonicalRequest, $amzDate);

        return [
            'x-amz-date'          => $amzDate,
            'x-amz-content-sha256' => $payloadSha256Hex,
            'Authorization'       => sprintf(
                '%s Credential=%s/%s/%s/%s/aws4_request, SignedHeaders=%s, Signature=%s',
                self::ALGORITHM,
                $this->accessKeyId,
                substr($amzDate, 0, 8),
                $this->region,
                $this->service,
                $signedHeaders,
                $signature,
            ),
        ];
    }

    /**
     * Presigned URL (query-string auth) for GET/PUT, bounded TTL.
     *
     * @param array<string, string> $extraHeaders extra headers to bind into the signature (e.g. content-type for a PUT) — the client MUST send exactly these for the URL to validate
     */
    public function presignedUrl(
        string $scheme,
        string $host,
        string $uri,
        string $method,
        int $ttlSeconds,
        string $amzDate,
        array $extraHeaders = [],
        array $extraQuery = [],
    ): string {
        $scope = sprintf('%s/%s/%s/aws4_request', substr($amzDate, 0, 8), $this->region, $this->service);

        $headers = ['host' => $host];

        foreach ($extraHeaders as $name => $value) {
            $headers[strtolower((string) $name)] = trim((string) $value);
        }

        ksort($headers);

        $signedHeaderNames = implode(';', array_keys($headers));

        $query = [
            'X-Amz-Algorithm'  => self::ALGORITHM,
            'X-Amz-Credential'  => $this->accessKeyId . '/' . $scope,
            'X-Amz-Date'        => $amzDate,
            'X-Amz-Expires'     => (string) max(1, $ttlSeconds),
            'X-Amz-SignedHeaders' => $signedHeaderNames,
        ];

        // S3-M08 (AST-S3-08): the response-* overrides (or any other
        // extra query parameters) join the SAME canonical querystring —
        // the signature covers them (tampering flips it).
        foreach ($extraQuery as $name => $value) {
            $query[strtolower((string) $name)] = (string) $value;
        }

        $canonicalQuery = $this->canonicalQueryString($query);

        $canonicalHeaders = $this->canonicalHeadersString($headers);

        $canonicalRequest = $method . "\n" . $uri . "\n" . $canonicalQuery . "\n"
            . $this->canonicalHeadersString($headers)
            . $signedHeaderNames . "\n" . 'UNSIGNED-PAYLOAD';

        $signature = $this->signature($canonicalRequest, $amzDate);

        return sprintf('%s://%s%s?%s&X-Amz-Signature=%s', $scheme, $host, $uri, $canonicalQuery, $signature);
    }

    public function emptyPayloadHash(): string
    {
        return self::EMPTY_PAYLOAD_SHA256;
    }

    public function hash(string $bytes): string
    {
        return hash('sha256', $bytes);
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    private function signature(string $canonicalRequest, string $amzDate): string
    {
        $scope = sprintf('%s/%s/%s/aws4_request', substr($amzDate, 0, 8), $this->region, $this->service);

        $stringToSign = implode("\n", [
            self::ALGORITHM,
            $amzDate,
            $scope,
            hash('sha256', $canonicalRequest),
        ]);

        $dateKey        = $this->hmac('AWS4' . $this->secretAccessKey, substr($amzDate, 0, 8));
        $regionKey      = $this->hmac($dateKey, $this->region);
        $serviceKey     = $this->hmac($regionKey, $this->service);
        $signingKey     = $this->hmac($serviceKey, 'aws4_request');

        return bin2hex($this->hmac($signingKey, $stringToSign));
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<string, string> lowercased, trimmed, sorted by name
     */
    private function canonicalHeaders(array $headers): array
    {
        $normalized = [];

        foreach ($headers as $name => $value) {
            $normalized[strtolower((string) $name)] = trim((string) $value);
        }

        ksort($normalized);

        return $normalized;
    }

    /**
     * @param array<string, string> $signed
     */
    private function canonicalHeadersString(array $signed): string
    {
        $lines = [];

        foreach ($signed as $name => $value) {
            $lines[] = $name . ':' . $value . "\n";
        }

        return implode('', $lines);
    }

    /** @param array<string, string> $query raw query params */
    private function canonicalQueryString(array $query): string
    {
        uksort($query, static fn (string $a, string $b): int => strcmp(rawurlencode($a), rawurlencode($b)));

        $pairs = [];

        foreach ($query as $name => $value) {
            $pairs[] = rawurlencode((string) $name) . '=' . rawurlencode((string) $value);
        }

        return implode('&', $pairs);
    }

    private function hmac(string $key, string $data): string
    {
        return hash_hmac('sha256', $data, $key, true);
    }
}
