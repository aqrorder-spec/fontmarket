<?php

/**
 * The S3-M10 local reference server — a standalone, SigV4-VERIFYING,
 * S3-compatible endpoint for the PHP built-in server
 * (php -S 127.0.0.1:<port> local-s3-reference-server.php).
 *
 * DELIBERATELY INDEPENDENT of the production S3SigV4Signer: this file
 * re-derives the canonical request, the string-to-sign, and the
 * signature straight from the AWS Signature Version 4 specification —
 * the proof's whole point is that an independent implementation agrees
 * with the adapter's wire behavior (a shared implementation would prove
 * nothing).
 *
 * Served surfaces (exactly what the FontMarket storage seam emits):
 *   - Authorization-header auth (PUT / GET / HEAD / DELETE / COPY with
 *     x-amz-copy-source + x-amz-metadata-directive), with the payload
 *     hash verified against the ACTUAL body (x-amz-content-sha256);
 *   - presigned query auth (X-Amz-*), UNSIGNED-PAYLOAD, the response-*
 *     overrides INSIDE the signed canonical query;
 *   - a fail-next-delete control flag (the durable-retry lane's forced
 *     500) driven by a marker file whose path arrives via the spawn
 *     environment;
 *   - a FILE-BACKED object store (the built-in server re-executes the
 *     router per request — no cross-request userland state exists),
 *     with per-object metadata (content-type / content-disposition /
 *     cache-control) so the M04 REPLACE lane is verifiable on the wire.
 *
 * FAKE credentials only (spawn-environment passed; never production).
 *
 * @covers S3-M10
 */

declare(strict_types=1);

const S3_PROOF_SERVER_VERSION = '1.1.0-s3-m11';

$accessKey = (string) (getenv('S3_PROOF_ACCESS_KEY') ?: 'fontmarket-proof-access');
$secretKey = (string) (getenv('S3_PROOF_SECRET_KEY') ?: 'fontmarket-proof-secret');
$region    = (string) (getenv('S3_PROOF_REGION') ?: 'us-east-1');
$bucket    = (string) (getenv('S3_PROOF_BUCKET') ?: 'fontmarket-proof');
$service   = 's3';
$failFlag  = (string) (getenv('S3_PROOF_FAIL_FLAG') ?: sys_get_temp_dir() . '/fontmarket-s3-proof-fail.flag');
$storePath = (string) (getenv('S3_PROOF_STORE') ?: sys_get_temp_dir() . '/fontmarket-s3-proof-store.json');

// S3-M11 venue extensions (the bounded "perluas server test" the work order
// §4.2 grants): (a) a REQUEST-POSTURE journal — every request's method,
// uri, content-length header, and body byte count, appended as JSON lines;
// (b) a truncate-next-GET flag — the NEXT GET answers with the FULL
// Content-Length header but only HALF the body bytes (the deterministic
// mid-transfer disconnect: curl 18). NEITHER records authorization
// headers, signatures, or any credential-shaped value.
$reqLog      = (string) (getenv('S3_PROOF_REQ_LOG') ?: sys_get_temp_dir() . '/fontmarket-s3-proof-reqlog.jsonl');
$truncFlag   = (string) (getenv('S3_PROOF_TRUNCATE_FLAG') ?: sys_get_temp_dir() . '/fontmarket-s3-proof-truncate.flag');

// ---------------------------------------------------------------------------
// The request facts
// ---------------------------------------------------------------------------

$method  = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$rawQuery = (string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_QUERY) ?: '');
$body     = (string) file_get_contents('php://input');
$headers  = [];

foreach (getallheaders() ?: [] as $name => $value) {
    $headers[strtolower((string) $name)] = trim((string) $value);
}

// S3-M11: the posture journal — recorded BEFORE verification so every
// request (403/400 lanes included) leaves its posture trace; no secrets.
recordRequest($reqLog, $method, $uriPath, $headers, $body);

// ---------------------------------------------------------------------------
// The object store (file-backed, lock-guarded)
// ---------------------------------------------------------------------------

/** @return array<string, array{bytes: string, meta: array<string, string>}> */
function storeRead(string $storePath): array
{
    if (! is_file($storePath)) {
        return [];
    }

    $raw = (string) file_get_contents($storePath);

    if ($raw === '') {
        return [];
    }

    $decoded = json_decode($raw, true);

    return is_array($decoded) ? $decoded : [];
}

function storeWrite(string $storePath, array $store): void
{
    file_put_contents($storePath, json_encode($store, JSON_UNESCAPED_SLASHES), LOCK_EX);
}

/**
 * S3-M11: append the request POSTURE facts to the journal — the wire
 * evidence the streaming lanes assert against. Posture facts ONLY:
 * method, uri, the request's content-length header (null when absent —
 * THE empty-body-GET signal), and the body byte count. Credentials,
 * signatures, and header VALUES beyond content-length are never
 * recorded.
 *
 * @param array<string, string> $headers
 */
function recordRequest(string $reqLog, string $method, string $uri, array $headers, string $body): void
{
    $contentLength = $headers['content-length'] ?? null;

    if ($contentLength === null && isset($_SERVER['CONTENT_LENGTH']) && $_SERVER['CONTENT_LENGTH'] !== '') {
        $contentLength = (string) $_SERVER['CONTENT_LENGTH'];
    }

    $entry = [
        'method'         => $method,
        'uri'            => $uri,
        'content_length' => $contentLength,
        'body_bytes'     => strlen($body),
        'ts'             => gmdate('c'),
    ];

    file_put_contents($reqLog, json_encode($entry, JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
}

// ---------------------------------------------------------------------------
// The INDEPENDENT SigV4 verification (spec-derived)
// ---------------------------------------------------------------------------

/** @return array<string, string> rawurl-encoded, sorted canonical query pairs */
function canonicalQueryPairs(string $rawQuery): array
{
    $pairs = [];

    if ($rawQuery !== '') {
        foreach (explode('&', $rawQuery) as $pair) {
            if ($pair === '' || strpos($pair, '=') === false) {
                continue;
            }

            [$name, $value] = explode('=', $pair, 2);

            $decodedName = rawurldecode($name);

            if ($decodedName === 'X-Amz-Signature') {
                continue;
            }

            $pairs[rawurlencode($decodedName)] = rawurlencode(rawurldecode($value));
        }
    }

    uksort($pairs, static fn (string $a, string $b): int => strcmp($a, $b));

    return $pairs;
}

/** @param array<string, string> $pairs */
function canonicalQueryString(array $pairs): string
{
    $encoded = [];

    foreach ($pairs as $name => $value) {
        $encoded[] = $name . '=' . $value;
    }

    return implode('&', $encoded);
}

/** @param list<string> $signedHeaderNames */
function canonicalHeadersString(array $headers, array $signedHeaderNames): string
{
    $lines = '';

    foreach ($signedHeaderNames as $name) {
        $value = $headers[$name] ?? '';
        $lines .= $name . ':' . $value . "\n";
    }

    return $lines;
}

function deriveSignature(string $canonicalRequest, string $amzDate, string $accessKey, string $secretKey, string $region, string $service): string
{
    $scope = substr($amzDate, 0, 8) . '/' . $region . '/' . $service . '/aws4_request';

    $stringToSign = implode("\n", [
        'AWS4-HMAC-SHA256',
        $amzDate,
        $scope,
        hash('sha256', $canonicalRequest),
    ]);

    $dateKey    = hash_hmac('sha256', substr($amzDate, 0, 8), 'AWS4' . $secretKey, true);
    $regionKey  = hash_hmac('sha256', $region, $dateKey, true);
    $serviceKey = hash_hmac('sha256', $service, $regionKey, true);
    $signingKey = hash_hmac('sha256', 'aws4_request', $serviceKey, true);

    return bin2hex(hash_hmac('sha256', $stringToSign, $signingKey, true));
}

function xmlError(int $status, string $code, string $message): void
{
    http_response_code($status);
    header('Content-Type: application/xml');

    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
        . '<Error><Code>' . htmlspecialchars($code, ENT_XML1) . '</Code>'
        . '<Message>' . htmlspecialchars($message, ENT_XML1) . '</Message>'
        . '<ServerVersion>' . S3_PROOF_SERVER_VERSION . '</ServerVersion></Error>';
}

/** @param array<string, string> $headers */
function verifyRequest(array $facts, array $headers, string $body, string $accessKey, string $secretKey, string $region, string $service): bool
{
    $authorization = $headers['authorization'] ?? '';

    if ($authorization !== '') {
        // ---- Authorization-header auth --------------------------------
        if (preg_match(
            '#^AWS4-HMAC-SHA256 Credential=(?P<akid>[^/]+)/(?P<date>\d{8})/' . preg_quote($region, '#') . '/' . preg_quote($service, '#') . '/aws4_request, SignedHeaders=(?P<signed>[A-Za-z0-9\-;:]+), Signature=(?P<signature>[0-9a-f]{64})$#',
            $authorization,
            $parsed,
        ) !== 1) {
            return false;
        }

        if ($parsed['akid'] !== $accessKey) {
            return false;
        }

        $amzDate     = $headers['x-amz-date'] ?? '';
        $payloadHash = $headers['x-amz-content-sha256'] ?? '';

        // The payload integrity: the SENT hash must equal the ACTUAL body's
        // hash (the in-transit tamper lane over real HTTP).
        if ($payloadHash === '' || hash('sha256', $body) !== $payloadHash) {
            return false;
        }

        $signedNames = explode(';', strtolower($parsed['signed']));
        $canonicalRequest = $facts['method'] . "\n" . $facts['uri'] . "\n" . $facts['canonicalQuery'] . "\n"
            . canonicalHeadersString($headers, $signedNames)
            . strtolower($parsed['signed']) . "\n" . $payloadHash;

        return hash_equals($parsed['signature'], deriveSignature($canonicalRequest, $amzDate, $accessKey, $secretKey, $region, $service));
    }

    // ---- Presigned query auth ------------------------------------------
    $pairs = [];

    foreach (explode('&', $facts['rawQuery']) as $pair) {
        if ($pair !== '' && strpos($pair, '=') !== false) {
            [$name, $value] = explode('=', $pair, 2);
            $pairs[rawurldecode($name)] = rawurldecode($value);
        }
    }

    $algorithm = $pairs['X-Amz-Algorithm'] ?? '';

    if ($algorithm !== 'AWS4-HMAC-SHA256') {
        return false;
    }

    $credential = $pairs['X-Amz-Credential'] ?? '';
    $amzDate    = $pairs['X-Amz-Date'] ?? '';
    $expires    = (int) ($pairs['X-Amz-Expires'] ?? 0);
    $signed     = strtolower($pairs['X-Amz-SignedHeaders'] ?? '');
    $signature  = $pairs['X-Amz-Signature'] ?? '';

    if ($credential !== $accessKey . '/' . substr($amzDate, 0, 8) . '/' . $region . '/' . $service . '/aws4_request') {
        return false;
    }

    // The TTL window: an expired URL is refused.
    if ($amzDate === '' || $expires <= 0 || time() > strtotime($amzDate) + $expires) {
        return false;
    }

    $signedNames  = explode(';', $signed);
    $headerValues = ['host' => $headers['host'] ?? ''];

    // The client MUST send exactly the signed headers (e.g. content-type
    // on a presigned PUT) — the values are read from the WIRE.
    foreach ($signedNames as $name) {
        if ($name === 'host') {
            continue;
        }

        if (! isset($headers[$name])) {
            return false;
        }

        $headerValues[$name] = $headers[$name];
    }

    $canonicalRequest = $facts['method'] . "\n" . $facts['uri'] . "\n" . $facts['canonicalQuery'] . "\n"
        . canonicalHeadersString($headerValues, $signedNames)
        . $signed . "\n" . 'UNSIGNED-PAYLOAD';

    return hash_equals($signature, deriveSignature($canonicalRequest, $amzDate, $accessKey, $secretKey, $region, $service));
}

// ---------------------------------------------------------------------------
// Dispatch
// ---------------------------------------------------------------------------

$facts = [
    'method'         => $method,
    'uri'            => $uriPath,
    'rawQuery'       => $rawQuery,
    'canonicalQuery' => canonicalQueryString(canonicalQueryPairs($rawQuery)),
];

$verified = verifyRequest($facts, $headers, $body, $accessKey, $secretKey, $region, $service);

if (! $verified) {
    xmlError(403, 'SignatureDoesNotMatch', 'The independently computed SigV4 signature does not match the request (or the payload hash failed, or the URL expired).');
    exit;
}

$store = storeRead($storePath);

// The path-style key: /<bucket>/<root>/<id>.<ext>
$trimmed = ltrim($uriPath, '/');
$bucketEncoded = rawurlencode($bucket);

if (strpos($trimmed, $bucketEncoded . '/') !== 0) {
    xmlError(400, 'InvalidBucket', 'The reference server serves the ' . $bucket . ' bucket in path style only.');
    exit;
}

$objectKey = substr($trimmed, strlen($bucketEncoded) + 1);
$objectKey = implode('/', array_map('rawurldecode', explode('/', $objectKey)));

$bucketPrefix = preg_quote($bucket, '#');

switch ($method) {
    case 'PUT':
        if (isset($headers['x-amz-copy-source'])) {
            // ---- COPY ----------------------------------------------------
            $copySource = ltrim($headers['x-amz-copy-source'], '/');
            $sourceKey  = preg_replace('#^' . $bucketPrefix . '/#', '', $copySource, 1);
            $sourceKey  = implode('/', array_map('rawurldecode', explode('/', (string) $sourceKey)));

            if (! isset($store[$sourceKey])) {
                xmlError(404, 'NoSuchKey', 'The copy source does not exist.');
                exit;
            }

            $meta = $store[$sourceKey]['meta'];

            if (($headers['x-amz-metadata-directive'] ?? '') === 'REPLACE') {
                // The M04 lane: only the SET facts ride the wire (S3
                // REPLACE semantics: the sent values replace the source
                // metadata; unset facts are absent, not defaulted).
                $meta = array_filter([
                    'content-type'        => $headers['content-type'] ?? null,
                    'content-disposition' => $headers['content-disposition'] ?? null,
                    'cache-control'      => $headers['cache-control'] ?? null,
                ], static fn ($value): bool => $value !== null);
            }

            $store[$objectKey] = ['bytes' => $store[$sourceKey]['bytes'], 'meta' => $meta];
            storeWrite($storePath, $store);

            http_response_code(200);
            header('Content-Type: application/xml');
            echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
                . '<CopyObjectResult><ETag>' . md5($store[$objectKey]['bytes']) . '</ETag></CopyObjectResult>';
            exit;
        }

        // ---- plain PUT -------------------------------------------------
        $store[$objectKey] = [
            'bytes' => $body,
            'meta'  => ['content-type' => $headers['content-type'] ?? 'application/octet-stream'],
        ];
        storeWrite($storePath, $store);

        http_response_code(200);
        header('ETag: "' . md5($body) . '"');
        exit;

    case 'GET':
        if (! isset($store[$objectKey])) {
            xmlError(404, 'NoSuchKey', 'The requested object does not exist.');
            exit;
        }

        $object = $store[$objectKey];
        $query  = [];

        foreach (explode('&', $rawQuery) as $pair) {
            if ($pair !== '' && strpos($pair, '=') !== false) {
                [$name, $value] = explode('=', $pair, 2);
                $query[rawurldecode($name)] = rawurldecode($value);
            }
        }

        // The response-* overrides (the M08 lane): signed query params the
        // server applies to the answer; the stored metadata otherwise.
        $contentType  = $query['response-content-type'] ?? $object['meta']['content-type'] ?? 'application/octet-stream';
        $disposition  = $query['response-content-disposition'] ?? $object['meta']['content-disposition'] ?? null;
        $cacheControl = $query['response-cache-control'] ?? $object['meta']['cache-control'] ?? null;

        // S3-M11: the deterministic partial-transfer lane — the flag makes
        // the NEXT GET promise the FULL Content-Length but deliver only
        // HALF the bytes (the mid-transfer disconnect: curl 18 — a
        // partial transfer the transport MUST refuse as a failure).
        if (is_file($truncFlag)) {
            @unlink($truncFlag);

            http_response_code(200);
            header('Content-Type: ' . $contentType);
            header('Content-Length: ' . strlen($object['bytes']));
            echo substr($object['bytes'], 0, (int) floor(strlen($object['bytes']) / 2));
            exit;
        }

        http_response_code(200);
        header('Content-Type: ' . $contentType);
        header('Content-Length: ' . strlen($object['bytes']));
        header('ETag: "' . md5($object['bytes']) . '"');

        if ($disposition !== null) {
            header('Content-Disposition: ' . $disposition);
        }

        if ($cacheControl !== null) {
            header('Cache-Control: ' . $cacheControl);
        }

        echo $object['bytes'];
        exit;

    case 'HEAD':
        if (! isset($store[$objectKey])) {
            http_response_code(404);
            exit;
        }

        $object = $store[$objectKey];

        http_response_code(200);
        header('Content-Type: ' . $object['meta']['content-type'] ?? 'application/octet-stream');
        header('Content-Length: ' . strlen($object['bytes']));
        header('ETag: "' . md5($object['bytes']) . '"');
        exit;

    case 'DELETE':
        if (is_file($failFlag)) {
            @unlink($failFlag);

            xmlError(500, 'InternalError', 'The forced server-side failure (the durable-retry lane): the next delete succeeds.');
            exit;
        }

        unset($store[$objectKey]);
        storeWrite($storePath, $store);

        http_response_code(204);
        exit;

    default:
        xmlError(405, 'MethodNotAllowed', 'The reference server serves the FontMarket storage seam only.');
        exit;
}
