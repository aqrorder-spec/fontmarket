<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Storage;

/**
 * REAL AWS S3 adapter (ADR-0022; owner decision 2026-12-22: AWS S3)
 * over the frozen StorageAdapterInterface / S3PresignedAdapterInterface
 * seams — pure-PHP SigV4 (S3SigV4Signer), NO AWS SDK dependency
 * (composer.json stays untouched, hard project rule).
 *
 * Environment configuration (names only — values NEVER in source
 * control; a missing mandatory set throws StorageAdapterException at
 * construction = fail-closed, mirroring the payment gateway posture):
 *   - asset.s3.bucket        (mandatory)
 *   - asset.s3.region        (mandatory)
 *   - asset.s3.accessKeyId   (mandatory, secret)
 *   - asset.s3.secretAccessKey (mandatory, secret)
 *   - asset.s3.endpoint      (optional host override, e.g. a regional
 *                              endpoint or an S3-compatible gateway;
 *                              CANONICAL BARE host[:port] ONLY — no
 *                              scheme/path/query/fragment/userinfo/
 *                              whitespace: the adapter prefixes its own
 *                              scheme onto this raw host string, so a
 *                              scheme-prefixed value would make the URL
 *                              host the SCHEME token, not the target
 *                              (HARN-08 fail-closed: construction
 *                              throws endpointNotCanonical))
 *   - asset.s3.pathStyle     (optional bool, default false = virtual-
 *                              hosted style)
 *   - asset.s3.useHttps      (optional bool, default true)
 *
 * Security posture:
 *   - object keys are server-minted OpaqueId values; the adapter
 *     validates the key SHAPE (same pattern as LocalFilesystemAdapter)
 *     before it ever reaches a URL — client paths never construct S3
 *     URIs;
 *   - every operation is SigV4-signed with the payload SHA-256
 *     (x-amz-content-sha256) so tampering in transit fails;
 *   - copy is quarantine->final promotion only (caller-side machine);
 *   - 403 answers fail closed (StorageAdapterException) — an access
 *     denial is never treated as "missing" or "success";
 *   - production bucket posture (Block Public Access + IAM least
 *     privilege) is owner-side configuration per WAV-01.
 *
 * MOCK vs REAL evidence note: adapter tests script the transport (fake)
 * — request/response CONTRACTS only. Verification against real AWS S3
 * (credentials, bucket policy, reachability) is owner-side work per
 * docs/audit/EXTERNAL-INTEGRATION-PLAN.md.
 *
 * @covers STR-001 STR-002 STR-003 STR-007 (ADR-0022)
 */
final class S3SigV4Adapter implements S3PresignedAdapterInterface
{
    private const KEY_PATTERN = '#^[a-z0-9-]+/[0-9A-Za-z]{22}\.[a-z0-9]{1,8}$#';

    /** Temp-file prefix for localReadablePath() materializations (AST-DC-04 release guard; TemporaryWorkspace::TEMP_FILE_PREFIX is the single source). */
    private const TEMP_PREFIX = TemporaryWorkspace::TEMP_FILE_PREFIX;

    /** S3-M03: the bounded per-process materialization workspace (concurrency budget + byte bound + crash sweep). */
    private readonly TemporaryWorkspace $workspace;

    private const DEFAULT_ENDPOINT_REGION_PREFIX = 's3.';

    private const DEFAULT_ENDPOINT_SUFFIX = '.amazonaws.com';

    public function __construct(
        private readonly string $bucket,
        private readonly string $region,
        private readonly S3SigV4Signer $signer,
        private readonly S3HttpTransport $transport,
        private readonly string $endpointHost = '',
        private readonly bool $pathStyle = false,
        private readonly bool $useHttps = true,
        ?TemporaryWorkspace $workspace = null,
    ) {
        $this->workspace = $workspace ?? new TemporaryWorkspace();

        if ($this->bucket === '' || $this->region === '') {
            throw StorageAdapterException::configurationMissing(
                'asset.s3.bucket / asset.s3.region are mandatory for the S3 adapter',
            );
        }

        // HARN-08: the endpoint is consumed as a RAW host string — the
        // adapter prefixes its own scheme and builds scheme://host[:port]/uri,
        // so anything but the canonical bare form would change the effective
        // URL host (e.g. "http://127.0.0.1:9100" -> host token "http").
        // Fail closed at construction: no request can ever be sent to a
        // target the caller did not spell out canonically. The harness
        // isolation gate (HarnessTargetIsolation) parses through the SAME
        // S3Endpoint contract, so gate and transport can never disagree.
        if ($this->endpointHost !== '' && S3Endpoint::parse($this->endpointHost) === null) {
            throw StorageAdapterException::endpointNotCanonical($this->endpointHost);
        }
    }

    /**
     * From environment (production factory — cURL transport). Missing
     * mandatory configuration throws (fail-closed); see class docblock
     * for the env names.
     */
    public static function fromEnvironment(): self
    {
        $accessKey = trim((string) env('asset.s3.accessKeyId', ''));
        $secretKey = trim((string) env('asset.s3.secretAccessKey', ''));

        if ($accessKey === '' || $secretKey === '') {
            throw StorageAdapterException::configurationMissing(
                'asset.s3.accessKeyId / asset.s3.secretAccessKey are mandatory for the S3 adapter (set them in the environment; secrets never live in source control)',
            );
        }

        $region = trim((string) env('asset.s3.region', ''));
        $bucket = trim((string) env('asset.s3.bucket', ''));

        return new self(
            $bucket,
            $region,
            new S3SigV4Signer($accessKey, $secretKey, $region),
            new CurlS3HttpTransport(),
            trim((string) env('asset.s3.endpoint', '')),
            self::boolish((string) env('asset.s3.pathStyle', '')),
            ! self::boolish((string) env('asset.s3.useHttp', '')),
        );
    }

    public function bucketName(): string
    {
        return $this->bucket . '@' . $this->region;
    }

    // ----------------------------------------------------------------
    // Object operations (SigV4 header auth)
    // ----------------------------------------------------------------

    public function put(string $objectKey, string $bytes, string $contentType): void
    {
        $this->assertWellFormedKey($objectKey);

        $payloadHash = $this->signer->hash($bytes);

        $response = $this->send('PUT', $this->uriOf($objectKey), [
            'host'         => $this->hostHeader(),
            'content-type' => $contentType,
        ], $payloadHash, $bytes);

        if (! $response->ok()) {
            throw StorageAdapterException::writeFailed($objectKey, 'S3 answered HTTP ' . $response->status);
        }
    }

    public function get(string $objectKey): ?string
    {
        $this->assertWellFormedKey($objectKey);

        $response = $this->send('GET', $this->uriOf($objectKey), [
            'host' => $this->hostHeader(),
        ], $this->signer->emptyPayloadHash(), '');

        if ($response->status === 404) {
            return null;
        }

        if (! $response->ok()) {
            throw StorageAdapterException::readFailed($objectKey, 'S3 answered HTTP ' . $response->status);
        }

        return $response->body;
    }

    /**
     * S3-M03 STREAMING read (AST-S3-05): the object's bytes flow into
     * the caller-owned writable destination through the transport's
     * streaming seam — no whole-body PHP string ever exists. Missing
     * objects fail closed (the localReadablePath contract); the optional
     * in-flight cap aborts over-large transfers with the typed
     * StorageSizeCapExceededException.
     *
     * S3-M11 (the real-wire proof's exposure): this lane previously sent
     * the transport a BARE URI (no scheme://host — curl 3 "no host part")
     * and UNSIGNED headers — the scripted-transport contract tests never
     * caught it because the fake transport accepted the shape. Over the
     * real wire it now rides the SAME fully-qualified, SigV4-signed
     * request the buffered send() lane builds: scheme://host + the
     * authorization headers, payload hash of the empty GET body.
     *
     * @param resource $destination caller-owned writable stream
     */
    public function readToStream(string $objectKey, $destination, ?int $maxBytes = null): void
    {
        $this->assertWellFormedKey($objectKey);

        $amzDate = gmdate('Ymd\THis\Z');
        $uri     = $this->uriOf($objectKey);
        $headers = ['host' => $this->hostHeader()];

        $signed = $this->signer->authorizationHeaders(
            'GET',
            $uri,
            $headers,
            $this->signer->emptyPayloadHash(),
            $amzDate,
        );

        try {
            $response = $this->transport->sendToStream(
                'GET',
                $this->scheme() . '://' . $this->hostHeader() . $uri,
                $headers + $signed,
                '',
                $destination,
                $maxBytes,
            );
        } catch (S3TransportFailure $failure) {
            if ($failure->isSizeCap()) {
                throw StorageSizeCapExceededException::sizeCapExceeded($objectKey, (int) $maxBytes);
            }

            throw StorageAdapterException::transportFailure($failure->getMessage());
        }

        if ($response->status === 404) {
            throw StorageAdapterException::missingObject($objectKey);
        }

        if (! $response->ok()) {
            throw StorageAdapterException::readFailed($objectKey, 'S3 answered HTTP ' . $response->status);
        }
    }

    public function exists(string $objectKey): bool
    {
        $this->assertWellFormedKey($objectKey);

        $response = $this->send('HEAD', $this->uriOf($objectKey), [
            'host' => $this->hostHeader(),
        ], $this->signer->emptyPayloadHash(), '');

        if ($response->status === 200) {
            return true;
        }

        if ($response->status === 404) {
            return false;
        }

        // 403 and anything else: indeterminate — fail closed.
        throw StorageAdapterException::readFailed($objectKey, 'S3 answered HTTP ' . $response->status);
    }

    public function delete(string $objectKey): void
    {
        $this->assertWellFormedKey($objectKey);

        $response = $this->send('DELETE', $this->uriOf($objectKey), [
            'host' => $this->hostHeader(),
        ], $this->signer->emptyPayloadHash(), '');

        // 2xx or 404 are acceptable (missing keys are OK by contract).
        if (! $response->ok() && $response->status !== 404) {
            throw StorageAdapterException::writeFailed($objectKey, 'S3 answered HTTP ' . $response->status);
        }
    }

    public function copy(string $sourceKey, string $targetKey, ?CopyObjectOptions $options = null): void
    {
        $this->assertWellFormedKey($sourceKey);
        $this->assertWellFormedKey($targetKey);

        $headers = [
            'host'              => $this->hostHeader(),
            'x-amz-copy-source' => $this->copySource($sourceKey),
        ];

        if ($options !== null && $options->metadataDirective === MetadataDirective::REPLACE) {
            // S3-M04 (AST-S3-02): the promotion's metadata replacement.
            // The directive + the caller's validated facts ride the SAME
            // header map the signer canonicalizes over — the SigV4
            // canonical request covers EXACTLY the headers on the wire
            // (T-S3-014), never a second parser.
            $headers['x-amz-metadata-directive'] = $options->metadataDirective->value;
            $headers                             = array_merge($headers, $options->metadataHeaders());
        }

        $response = $this->send(
            'PUT',
            $this->uriOf($targetKey),
            $headers,
            $this->signer->emptyPayloadHash(),
            '',
        );

        if (! $response->ok()) {
            throw StorageAdapterException::writeFailed($targetKey, 'S3 answered HTTP ' . $response->status);
        }
    }

    public function localReadablePath(string $objectKey): string
    {
        // S3-M03 (AST-S3-05): the bounded, HEAD-first, STREAMED
        // materialization — the baseline's whole-body get() ->
        // tempnam -> file_put_contents carried TWO full in-memory copies
        // before any consumer ever ran. Now: the size gate resolves via
        // the AST-DC-06 HEAD seam BEFORE a single byte transfers; the
        // bytes stream into the temp file through the transport's
        // streaming seam (the response body never becomes a PHP string);
        // a failed transfer leaves no residue; the concurrency budget
        // fails closed before ANY network I/O when the workspace is
        // exhausted.
        $this->assertWellFormedKey($objectKey);

        $path = tempnam(sys_get_temp_dir(), self::TEMP_PREFIX);

        if ($path === false) {
            throw StorageAdapterException::readFailed($objectKey, 'could not materialize a local temp file');
        }

        try {
            $this->workspace->register($path);
        } catch (StorageAdapterException $budget) {
            @unlink($path);

            throw $budget;
        }

        try {
            $size = $this->sizeBytes($objectKey);

            if ($size === null) {
                throw StorageAdapterException::missingObject($objectKey);
            }

            $bound = $this->workspace->maxFileBytes();

            if ($size > $bound) {
                // The pre-download refusal: ZERO bytes transferred.
                throw StorageSizeCapExceededException::sizeCapExceeded($objectKey, $bound);
            }

            $handle = @fopen($path, 'wb');

            if ($handle === false) {
                throw StorageAdapterException::readFailed($objectKey, 'could not open the local temp file');
            }

            try {
                $this->readToStream($objectKey, $handle, $bound);
            } finally {
                fclose($handle);
            }

            return $path;
        } catch (\Throwable $failure) {
            // finally-cleanup: an aborted/failed materialization leaves
            // NO fm-s3-* residue, and the budget slot goes back.
            $this->workspace->unregister($path);
            @unlink($path);

            throw $failure;
        }
    }

    public function releaseLocalPath(string $path): void
    {
        // AST-DC-04: release ONLY the temp files THIS adapter materialized
        // (prefix + inside the system temp dir) — a foreign path is a
        // no-op, never a delete, and the local-adapter live-object path
        // contract is untouched (each adapter interprets its own paths).
        if ($path === '' || ! str_starts_with(basename($path), self::TEMP_PREFIX)) {
            return;
        }

        $tempBase = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        if (! str_starts_with($path, $tempBase)) {
            return;
        }

        @unlink($path);

        // S3-M03: the budget slot goes back with the file.
        $this->workspace->unregister($path);
    }

    public function sizeBytes(string $objectKey): ?int
    {
        // AST-DC-06: HEAD the object (empty payload) and read content-length
        // from the captured response headers — the byte-cap guard resolves
        // WITHOUT ferrying the object through the request worker.
        $this->assertWellFormedKey($objectKey);

        $response = $this->send('HEAD', $this->uriOf($objectKey), [
            'host' => $this->hostHeader(),
        ], $this->signer->emptyPayloadHash(), '');

        if ($response->status === 404) {
            return null;
        }

        if (! $response->ok()) {
            throw StorageAdapterException::readFailed($objectKey, 'S3 answered HTTP ' . $response->status);
        }

        $length = $response->header('content-length');

        return $length === null || ! ctype_digit($length) ? null : (int) $length;
    }

    // ----------------------------------------------------------------
    // Presigned URLs (query auth) — STR-003
    // ----------------------------------------------------------------

    public function presign(string $objectKey, string $method, int $ttlSeconds): ?string
    {
        $upper = strtoupper($method);

        if ($upper !== 'GET' && $upper !== 'PUT') {
            return null; // presign supports GET/PUT only
        }

        $this->assertWellFormedKey($objectKey);

        return $this->signer->presignedUrl(
            $this->scheme(),
            $this->hostHeader(),
            $this->uriOf($objectKey),
            $upper,
            $ttlSeconds,
            gmdate('Ymd\THis\Z'),
        );
    }

    /**
     * @return array{url: string, expires_at: string, required_headers: array<string, string>}
     */
    public function presignUpload(string $objectKey, string $contentType, int $ttlSeconds): array
    {
        $this->assertWellFormedKey($objectKey);

        // STR-003: bound to EXACTLY key + method + content-type + TTL.
        $url = $this->signer->presignedUrl(
            $this->scheme(),
            $this->hostHeader(),
            $this->uriOf($objectKey),
            'PUT',
            $ttlSeconds,
            gmdate('Ymd\THis\Z'),
            ['content-type' => $contentType],
        );

        return [
            'url'               => $url,
            'expires_at'        => gmdate('Y-m-d H:i:s', time() + max(1, $ttlSeconds)),
            'required_headers'  => ['Content-Type' => $contentType],
        ];
    }

    /**
     * @return array{url: string, expires_at: string}
     */
    public function presignDownload(string $objectKey, int $ttlSeconds, ?array $responseOverrides = null): array
    {
        $this->assertWellFormedKey($objectKey);

        // S3-M08 (AST-S3-08): the response-* overrides join the SIGNED
        // canonical query — the buyer's presigned GET answers with the
        // attachment disposition, the validated MIME, and the private
        // cache posture without any proxy hop.
        $extraQuery = [];

        foreach ($responseOverrides ?? [] as $name => $value) {
            $extraQuery[strtolower((string) $name)] = (string) $value;
        }

        $url = $this->signer->presignedUrl(
            $this->scheme(),
            $this->hostHeader(),
            $this->uriOf($objectKey),
            'GET',
            $ttlSeconds,
            gmdate('Ymd\THis\Z'),
            [],
            $extraQuery,
        );

        return [
            'url'        => $url,
            'expires_at' => gmdate('Y-m-d H:i:s', time() + max(1, $ttlSeconds)),
        ];
    }

    // ----------------------------------------------------------------
    // Internals
    // ----------------------------------------------------------------

    /**
     * Signed request through the transport seam.
     *
     * @param array<string, string> $headers unsigned header map (host + op-specific)
     */
    private function send(string $method, string $uri, array $headers, string $payloadHash, string $body): S3HttpResponse
    {
        $amzDate = gmdate('Ymd\THis\Z');

        $signed = $this->signer->authorizationHeaders(
            $method,
            $uri,
            $headers,
            $payloadHash,
            $amzDate,
        );

        try {
            return $this->transport->send(
                $method,
                $this->scheme() . '://' . $this->hostHeader() . $uri,
                $headers + $signed,
                $body,
            );
        } catch (S3TransportFailure $failure) {
            throw StorageAdapterException::transportFailure($failure->getMessage());
        }
    }

    /** Virtual-hosted or path-style host header. */
    private function hostHeader(): string
    {
        $host = $this->endpointHost !== ''
            ? $this->endpointHost
            : self::DEFAULT_ENDPOINT_REGION_PREFIX . $this->region . self::DEFAULT_ENDPOINT_SUFFIX;

        return $this->pathStyle ? $host : $this->bucket . '.' . $host;
    }

    /** URI for the key: path-style carries the bucket in the path. */
    private function uriOf(string $objectKey): string
    {
        $encodedKey = implode('/', array_map(
            static fn (string $segment): string => rawurlencode($segment),
            explode('/', $objectKey),
        ));

        return $this->pathStyle
            ? '/' . rawurlencode($this->bucket) . '/' . $encodedKey
            : '/' . $encodedKey;
    }

    /** Copy-source header value (path-style vs virtual-hosted). */
    private function copySource(string $sourceKey): string
    {
        return $this->pathStyle
            ? '/' . rawurlencode($this->bucket) . '/' . implode('/', array_map('rawurlencode', explode('/', $sourceKey)))
            : '/' . $this->bucket . '/' . implode('/', array_map('rawurlencode', explode('/', $sourceKey)));
    }

    private function scheme(): string
    {
        return $this->useHttps ? 'https' : 'http';
    }

    private function assertWellFormedKey(string $objectKey): void
    {
        if (preg_match(self::KEY_PATTERN, $objectKey) !== 1) {
            throw StorageAdapterException::malformedKey($objectKey);
        }
    }

    private static function boolish(string $value): bool
    {
        $normalized = strtolower(trim($value));

        return $normalized === '1' || $normalized === 'true' || $normalized === 'yes' || $normalized === 'on';
    }
}
