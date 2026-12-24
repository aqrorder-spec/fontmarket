#!/usr/bin/env php
<?php

/**
 * Fake PayPal HTTP server for PayPalHttpTransportLaneTest (PAY-005 wave
 * 4) — a standalone PHP process speaking minimal HTTP/1.1 so the REAL
 * cURL transport (CurlPayPalHttpTransport — the production transport
 * seam) is exercised over a real socket on 127.0.0.1, the same
 * pattern the fake clamd server established for the scanner lane.
 *
 * Endpoints (sequential connections, Connection: close per request):
 *   POST /v1/oauth2/token                -> 200 {access_token, expires_in}
 *   POST /v2/checkout/orders/{id}/capture -> mode-dependent:
 *     completed  -> 201 COMPLETED + captures[] (the happy capture)
 *     declined   -> 201 DECLINED + captures[]
 *     unapproved -> 422 UNPROCESSABLE_ENTITY / ORDER_NOT_APPROVED
 *     garbage    -> 200 with a NON-JSON body
 *     drop       -> connection closed with NO response
 *   POST /v2/payments/captures/{id}/refund (P1-RF-02, always served):
 *     the movement id is derived DETERMINISTICALLY from the
 *     PayPal-Request-Id operation key (same key -> SAME movement,
 *     distinct key -> DISTINCT movement) and the custom_id echoes the
 *     request body; the up link points at the refunded capture.
 *   GET  /v2/payments/refunds/{id} (P1-RF-02): the stored movement's
 *     resource (custom_id + up link + amount + the scripted status).
 *   P1-RF-02 follow-up (retry & recovery): argv[3] scripts the refund
 *     movement STATUS (default COMPLETED — PENDING / CANCELLED / an
 *     unknown vocabulary are exercised end-to-end over the real
 *     transport); mode 'refund-drop' commits the FIRST refund movement
 *     server-side then DROPS its response — the R6 drop-after-commit
 *     posture (a replay with the same key answers the SAME movement).
 *   token-fail mode: the OAuth endpoint answers 500 instead.
 *
 * Every request is journaled (JSON line: method, path, Authorization +
 * PayPal-Request-Id + Content-Type headers, body) to <port>.journal for
 * byte-level assertions; <port>.ready marks the listener; <port>.err
 * carries self-diagnostics.
 *
 * This is test infrastructure (a protocol-level MOCK, loopback-only —
 * the transport itself refuses plain http:// to any non-loopback host)
 * — never shipped, never registered in module bindings.
 */

declare(strict_types=1);

$port = (int) ($argv[1] ?? 0);
$mode = (string) ($argv[2] ?? 'completed');
$refundStatus = (string) ($argv[3] ?? 'COMPLETED'); // P1-RF-02 follow-up: the scripted movement status

if ($port <= 0) {
    fwrite(STDERR, "usage: fake_paypal_http_server.php <port> <completed|declined|unapproved|garbage|drop|refund-drop|token-fail> [refundStatus]\n");
    exit(1);
}

$dir    = __DIR__;
$marker = static function (string $name, string $content) use ($dir, $port): void {
    file_put_contents($dir . '/' . $port . '.' . $name, $content . "\n", FILE_APPEND);
};

$server = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);

if ($server === false) {
    $marker('err', sprintf('listen failed: (%d) %s', $errno, $errstr));
    fwrite(STDERR, "fake paypal http: listen failed: $errstr\n");
    exit(1);
}

$marker('ready', 'up');

// Serve until killed; one request per connection, sequential.
while (true) {
    $connection = @stream_socket_accept($server, 3600);

    if ($connection === false) {
        continue;
    }

    stream_set_timeout($connection, 10);

    $request = null;

    try {
        $request = read_request($connection);
    } catch (\Throwable $failure) {
        $marker('err', 'read failed: ' . $failure->getMessage());
    }

    if ($request === null) {
        fclose($connection);
        continue;
    }

    $marker('journal', (string) json_encode([
        'method'  => $request['method'],
        'path'    => $request['path'],
        'headers' => [
            'Authorization'    => $request['headers']['authorization'] ?? '',
            'PayPal-Request-Id' => $request['headers']['paypal-request-id'] ?? '',
            'Content-Type'    => $request['headers']['content-type'] ?? '',
        ],
        'body'     => $request['body'],
    ], JSON_UNESCAPED_SLASHES));

    if ($mode === 'drop') {
        // Close WITHOUT any response — the transport must fail closed.
        fclose($connection);
        continue;
    }

    // P1-RF-02 follow-up (retry & recovery): the R6 drop-after-commit
    // posture — the FIRST refund POST commits its movement server-side
    // but its RESPONSE is dropped; every later request is served
    // normally.
    if ($mode === 'refund-drop') {
        $isRefundPost = $request['method'] === 'POST'
            && str_starts_with((string) $request['path'], '/v2/payments/captures/')
            && str_ends_with((string) $request['path'], '/refund');

        // ONLY a refund POST consumes the drop-after-commit flag (the
        // OAuth token request must be answered first).
        if ($isRefundPost && drop_next_refund_response()) {
            commit_refund_movement($request, $refundStatus);
            fclose($connection); // committed server-side, response dropped
            continue;
        }
    }

    $response = response_for($request, $mode, $refundStatus);

    [$status, $body] = $response;

    $head = sprintf(
        "HTTP/1.1 %d %s\r\nContent-Type: application/json\r\nContent-Length: %d\r\nConnection: close\r\n\r\n",
        $status,
        $status === 201 ? 'Created' : ($status === 200 ? 'OK' : 'Error'),
        strlen($body),
    );

    fwrite($connection, $head . $body);
    fclose($connection);
}

/**
 * @return array{method: string, path: string, headers: array<string, string>, body: string}|null
 */
function read_request($connection): ?array
{
    $raw = '';

    while (! str_contains($raw, "\r\n\r\n")) {
        $chunk = fread($connection, 8192);

        if ($chunk === false || $chunk === '') {
            return null;
        }

        $raw .= $chunk;

        if (strlen($raw) > 65536) {
            return null; // header flood guard
        }
    }

    // fread may deliver MORE than the header terminator in one chunk —
    // the excess bytes are the START of the body and MUST be carried
    // into the body read (otherwise the body read blocks forever on
    // bytes that were already consumed — the classic pipelining bug).
    $terminatorAt = (int) strpos($raw, "\r\n\r\n");
    $headerText   = substr($raw, 0, $terminatorAt);
    $body         = substr($raw, $terminatorAt + 4);

    $lines = explode("\r\n", $headerText);
    $requestLine = (string) array_shift($lines);

    $parts = explode(' ', trim($requestLine));

    if (count($parts) < 2) {
        return null;
    }

    [$method, $path] = $parts;

    $headers = [];

    foreach ($lines as $line) {
        $position = strpos($line, ':');

        if ($position === false) {
            continue;
        }

        $headers[strtolower(trim(substr($line, 0, $position)))] = trim(substr($line, $position + 1));
    }

    $length = (int) ($headers['content-length'] ?? 0);

    while (strlen($body) < $length) {
        $chunk = fread($connection, $length - strlen($body));

        if ($chunk === false || $chunk === '') {
            break;
        }

        $body .= $chunk;
    }

    return [
        'method'  => (string) $method,
        'path'     => (string) $path,
        'headers' => $headers,
        'body'    => $body,
    ];
}

/**
 * The refund MOVEMENT store (P1-RF-02) — process-lifetime, keyed by the
 * PayPal-Request-Id operation key: SAME key -> the SAME movement (the
 * provider idempotency replay answers the ORIGINAL movement, whatever
 * the retried body says), DISTINCT key -> a DISTINCT movement. This is
 * the protocol-level model of PayPal's request-idempotency contract
 * that the operation-identity remediation depends on.
 *
 * @return array<string, array<string, mixed>>
 */
function &refund_movements(): array
{
    static $movements = [];

    return $movements;
}

/**
 * The movement id is DERIVED from the operation key (never from the
 * amount or the capture id): deterministic sha1 prefix, so a replayed
 * key re-derives the identical movement id while two distinct
 * same-amount operations on one capture derive distinct ids.
 */
function refund_movement_id(string $key): string
{
    return 'REFUND-HTTP-' . strtoupper(substr(sha1($key), 0, 17));
}

/**
 * The drop-after-commit flag (mode refund-drop): drops ONLY the first
 * refund POST's response — the movement itself is already committed.
 */
function drop_next_refund_response(): bool
{
    static $dropNext = true;

    $shouldDrop = $dropNext;
    $dropNext   = false;

    return $shouldDrop;
}

/**
 * Commit (or replay) the refund movement server-side WITHOUT answering —
 * the R6 half of the protocol: the movement exists from now on, keyed by
 * the PayPal-Request-Id operation key.
 *
 * @return array<string, mixed> the committed movement
 */
function commit_refund_movement(array $request, string $refundStatus): array
{
    $path = (string) $request['path'];
    $prefixLen = strlen('/v2/payments/captures/');
    $captureId = substr($path, $prefixLen, -strlen('/refund'));

    $body  = json_decode((string) ($request['body'] ?? ''), true);
    $body  = is_array($body) ? $body : [];

    $key = (string) ($request['headers']['paypal-request-id'] ?? '');

    if ($key === '') {
        $key = 'keyless:' . sha1((string) ($request['body'] ?? ''));
    }

    $movements = &refund_movements();

    if (isset($movements[$key])) {
        return $movements[$key];
    }

    $movement = [
        'id'          => refund_movement_id($key),
        'status'      => $refundStatus,
        'amount'      => is_array($body['amount'] ?? null) ? $body['amount'] : ['currency_code' => 'USD', 'value' => '45.00'],
        'custom_id'   => (string) ($body['custom_id'] ?? ''),
        'capture_id'  => $captureId,
    ];

    $movements[$key] = $movement;

    return $movement;
}

/**
 * @return array{int, string}
 */
function response_for(array $request, string $mode, string $refundStatus = 'COMPLETED'): array
{
    $path = (string) $request['path'];

    // The OAuth endpoint serves every mode except token-fail.
    if ($path === '/v1/oauth2/token') {
        if ($mode === 'token-fail') {
            return [500, '{"error":"server_error"}'];
        }

        return [200, '{"access_token":"http-lane-token","expires_in":3600}'];
    }

    if ($mode === 'garbage') {
        return [200, 'not-json{{{'];
    }

    // ----------------------------------------------------------------
    // P1-RF-02 refund endpoints (always served — the refund lane rides
    // the same real transport as the capture lane).
    // ----------------------------------------------------------------
    if ($request['method'] === 'POST' && str_starts_with($path, '/v2/payments/captures/') && str_ends_with($path, '/refund')) {
        $prefixLen = strlen('/v2/payments/captures/');
        $captureId = substr($path, $prefixLen, -strlen('/refund'));

        $body  = json_decode((string) ($request['body'] ?? ''), true);
        $body  = is_array($body) ? $body : [];

        // The operation key: the PayPal-Request-Id header (our adapter
        // ALWAYS sends it); a keyless caller degrades to a body-derived
        // one-shot key (never replayable — honest about the defect).
        $key = (string) ($request['headers']['paypal-request-id'] ?? '');

        if ($key === '') {
            $key = 'keyless:' . sha1((string) ($request['body'] ?? ''));
        }

        $movements = &refund_movements();

        if (isset($movements[$key])) {
            $movement = $movements[$key];
        } else {
            $movement = [
                'id'          => refund_movement_id($key),
                'status'      => $refundStatus,
                'amount'      => is_array($body['amount'] ?? null) ? $body['amount'] : ['currency_code' => 'USD', 'value' => '45.00'],
                'custom_id'   => (string) ($body['custom_id'] ?? ''),
                'capture_id'  => $captureId,
            ];

            $movements[$key] = $movement;
        }

        return [201, (string) json_encode([
            'id'            => $movement['id'],
            'status'        => $movement['status'],
            'amount'        => $movement['amount'],
            'custom_id'     => $movement['custom_id'],
            'links'         => [
                ['rel' => 'up', 'href' => 'https://api-m.sandbox.paypal.com/v2/payments/captures/' . $movement['capture_id']],
            ],
        ], JSON_UNESCAPED_SLASHES)];
    }

    if ($request['method'] === 'GET' && str_starts_with($path, '/v2/payments/refunds/')) {
        $refundId = substr($path, strlen('/v2/payments/refunds/'));

        if ($refundId !== '' && ! str_contains($refundId, '/')) {
            foreach (refund_movements() as $movement) {
                if (($movement['id'] ?? '') === $refundId) {
                    return [200, (string) json_encode([
                        'id'        => $movement['id'],
                        'status'    => $movement['status'],
                        'amount'    => $movement['amount'],
                        'custom_id' => $movement['custom_id'],
                        'links'     => [
                            ['rel' => 'up', 'href' => 'https://api-m.sandbox.paypal.com/v2/payments/captures/' . $movement['capture_id']],
                        ],
                    ], JSON_UNESCAPED_SLASHES)];
                }
            }
        }

        return [404, '{"name":"NOT_FOUND"}'];
    }

    if ($mode === 'unapproved' && str_starts_with($path, '/v2/checkout/orders/')) {
        return [422, (string) json_encode([
            'name'    => 'UNPROCESSABLE_ENTITY',
            'message' => 'The requested action could not be performed',
            'details' => [['issue' => 'ORDER_NOT_APPROVED']],
        ])];
    }

    if (str_starts_with($path, '/v2/checkout/orders/') && str_ends_with($path, '/capture')) {
        $declined = $mode === 'declined';

        return [201, (string) json_encode([
            'id'     => 'PAYID-HTTP-1',
            'status' => $declined ? 'DECLINED' : 'COMPLETED',
            'purchase_units' => [
                [
                    'reference_id' => '1',
                    'custom_id'    => 'FM-HttpLaneTest0000001',
                    'payments'    => [
                        'captures' => [
                            [
                                'id'     => 'CAPTURE-HTTP-LANE',
                                'status' => $declined ? 'DECLINED' : 'COMPLETED',
                                'amount' => ['currency_code' => 'USD', 'value' => '45.00'],
                            ],
                        ],
                    ],
                ],
            ],
        ])];
    }

    return [404, '{"name":"NOT_FOUND"}'];
}
