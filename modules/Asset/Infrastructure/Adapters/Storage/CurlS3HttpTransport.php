<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Storage;

/**
 * cURL-based S3 transport (production side of the seam; ADR-0022).
 *
 * Security posture: TLS peer + hostname verification ON (never
 * disabled), no redirects, connect + read timeouts. Protocols: HTTP is
 * allowed ONLY as the explicitly-configured scheme (AST-DC-05, batch C):
 * the URL is constructed in-process from owner configuration — the
 * S3-compatible-gateway lane (ADR-0022 owner decision, LocalStack/MinIO)
 * needs the plaintext posture for local endpoints, and production guards
 * it separately (ProductionPostureGuard's useHttp violation). Credentials
 * live in signed headers computed by the adapter — they are never logged
 * and never appear in failure messages.
 */
final class CurlS3HttpTransport implements S3HttpTransport
{
    private const CONNECT_TIMEOUT_SECONDS = 5;

    private const READ_TIMEOUT_SECONDS = 30;

    public function __construct(
        private readonly int $connectTimeout = self::CONNECT_TIMEOUT_SECONDS,
        private readonly int $readTimeout = self::READ_TIMEOUT_SECONDS,
    ) {
    }

    public function send(string $method, string $url, array $headers, string $body): S3HttpResponse
    {
        $headerLines = [];

        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        $handle = curl_init();

        if ($handle === false) {
            throw S3TransportFailure::forSend($method, 'curl_init failed');
        }

        // AST-DC-06 (batch C): capture the response headers (lowercase map)
        // so HEAD answers can carry content-length to the sizeBytes() seam.
        $responseHeaders = [];

        $onHeaderLine = static function ($curl, string $line) use (&$responseHeaders): int {
            $length = strlen($line);

            if ($length > 2 && strpos($line, ':') !== false) {
                [$name, $value] = explode(':', $line, 2);

                $responseHeaders[strtolower(trim($name))] = trim($value);
            }

            return $length;
        };

        // S3-M10 (the local proof's first real-wire HEAD): CURLOPT_POSTFIELDS
        // — even an EMPTY string — flips cURL into POST-shaped response
        // expectations, so a HEAD answer (Content-Length: <object size>, NO
        // body) died as curl 18 "end of response with N bytes missing".
        // Fix: an empty body never rides POSTFIELDS, and a HEAD sets
        // NOBODY so cURL expects the header-only answer (the exact
        // posture real S3 clients use).
        $options = [
            CURLOPT_URL            => $url,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headerLines,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT        => $this->readTimeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            // AST-DC-05 (batch C): the scheme is chosen in-process from
            // explicit owner config — the transport honors it instead of
            // dying in a cryptic curl protocol error (useHttp=true was
            // previously accepted by the adapter but refused here).
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => 0,
            CURLOPT_HEADERFUNCTION => $onHeaderLine,
        ];

        if ($body !== '') {
            $options[CURLOPT_POSTFIELDS] = $body;
        }

        if ($method === 'HEAD') {
            $options[CURLOPT_NOBODY] = true;
        }

        curl_setopt_array($handle, $options);

        $responseBody = curl_exec($handle);

        if ($responseBody === false) {
            $errno = curl_errno($handle);
            $error = curl_error($handle);
            curl_close($handle);

            throw S3TransportFailure::forCurl($method, 's3-endpoint', $errno, $error);
        }

        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        curl_close($handle);

        return new S3HttpResponse($status, (string) $responseBody, $responseHeaders);
    }

    /**
     * S3-M03 STREAMING lane: the response body bytes flow straight into
     * the caller-owned writable destination through a COUNTING write
     * callback — the object never becomes a PHP string in this worker
     * (AST-S3-05).
     *
     * The optional in-flight byte cap aborts the transfer: the callback
     * refuses to buffer beyond the cap (a short return aborts the
     * transfer, surfacing as CURLE_WRITE_ERROR, which we report as the
     * size-cap S3TransportFailure). A genuine write failure (disk full)
     * with a cap set is CONSERVATIVELY reported on the same typed path —
     * the caller's remediation (refuse, never retry the unbounded read)
     * is the safe action for both.
     *
     * @param resource $destination caller-owned writable stream
     * @param array<string, string> $headers
     */
    public function sendToStream(string $method, string $url, array $headers, string $body, $destination, ?int $maxBytes): S3HttpResponse
    {
        $headerLines = [];

        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        $handle = curl_init();

        if ($handle === false) {
            throw S3TransportFailure::forSend($method, 'curl_init failed');
        }

        // AST-DC-06: the shared header capture (HEAD answers carry
        // content-length to the sizeBytes() seam).
        $responseHeaders = [];

        $onHeaderLine = static function ($curl, string $line) use (&$responseHeaders): int {
            $length = strlen($line);

            if ($length > 2 && strpos($line, ':') !== false) {
                [$name, $value] = explode(':', $line, 2);

                $responseHeaders[strtolower(trim($name))] = trim($value);
            }

            return $length;
        };

        $received     = 0;
        $capAttempted = 0;

        // The counting write callback: every body chunk is written to the
        // destination COMPLETELY (short fwrites retried); the byte count
        // feeds the in-flight cap — over the cap, the callback refuses the
        // chunk (return 0), which aborts the transfer.
        $onBodyChunk = static function ($curl, string $chunk) use ($destination, $maxBytes, &$received, &$capAttempted): int {
            $length = strlen($chunk);

            if ($maxBytes !== null && $received + $length > $maxBytes) {
                $capAttempted = $received + $length;

                return 0;
            }

            $sent = 0;

            while ($sent < $length) {
                $written = @fwrite($destination, substr($chunk, $sent));

                if ($written === false || $written === 0) {
                    return 0; // dead destination — abort the transfer
                }

                $sent += $written;
            }

            $received += $length;

            return $length;
        };

        // S3-M11 (the real-wire streaming proof's exposure — the M10 HEAD
        // posture parity): CURLOPT_POSTFIELDS — even an EMPTY string —
        // flips cURL into POST-shaped request expectations, so the GET a
        // streaming read sends would ride a body-shaped Content-Length
        // posture on the wire. Fix: an empty body never rides POSTFIELDS,
        // and a HEAD sets NOBODY (the exact posture the buffered send()
        // lane adopted in S3-M10 — now shared by the streaming lane).
        $options = [
            CURLOPT_URL             => $url,
            CURLOPT_CUSTOMREQUEST   => $method,
            CURLOPT_RETURNTRANSFER  => false,
            CURLOPT_HTTPHEADER      => $headerLines,
            CURLOPT_CONNECTTIMEOUT  => $this->connectTimeout,
            CURLOPT_TIMEOUT         => $this->readTimeout,
            CURLOPT_FOLLOWLOCATION  => false,
            CURLOPT_SSL_VERIFYPEER  => true,
            CURLOPT_SSL_VERIFYHOST  => 2,
            CURLOPT_PROTOCOLS       => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => 0,
            CURLOPT_HEADERFUNCTION  => $onHeaderLine,
            CURLOPT_WRITEFUNCTION   => $onBodyChunk,
        ];

        if ($body !== '') {
            $options[CURLOPT_POSTFIELDS] = $body;
        }

        if ($method === 'HEAD') {
            $options[CURLOPT_NOBODY] = true;
        }

        curl_setopt_array($handle, $options);

        $ok = curl_exec($handle);

        if ($ok === false) {
            $errno = curl_errno($handle);
            $error = curl_error($handle);
            curl_close($handle);

            if ($capAttempted > 0 && $maxBytes !== null) {
                throw S3TransportFailure::forSizeCap($capAttempted, $maxBytes);
            }

            throw S3TransportFailure::forCurl($method, 's3-endpoint', $errno, $error);
        }

        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        curl_close($handle);

        // The bytes went to the destination — the envelope body is empty.
        return new S3HttpResponse($status, '', $responseHeaders);
    }
}
