<?php

declare(strict_types=1);

namespace Modules\Payment\Infrastructure\Adapters\PayPal;

/**
 * cURL-based PayPal REST transport (production side of the transport
 * seam; ADR-0021).
 *
 * Security posture:
 *   - TLS peer + hostname verification ON (CURLOPT_SSL_VERIFYPEER/
 *     SSL_VERIFYHOST 2 — never disabled);
 *   - no redirects followed;
 *   - connect + read timeouts (fail-closed, never hang a request
 *     thread);
 *   - NO credentials are ever logged or embedded in error strings
 *     (PayPalTransportFailure carries method/path/reason only).
 *
 * This class performs live network I/O. Inside CI it is never
 * exercised against the real PayPal endpoints — every adapter test
 * uses the scripted fake transport (mock); sandbox/live connectivity
 * verification is owner-side work per the external integration plan.
 */
final class CurlPayPalHttpTransport implements PayPalHttpTransport
{
    private const CONNECT_TIMEOUT_SECONDS = 5;

    private const READ_TIMEOUT_SECONDS = 20;

    public function __construct(
        private readonly int $connectTimeout = self::CONNECT_TIMEOUT_SECONDS,
        private readonly int $readTimeout = self::READ_TIMEOUT_SECONDS,
    ) {
    }

    public function send(string $method, string $url, array $headers, string $body): PayPalHttpResponse
    {
        $headerLines = [];

        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }

        $handle = curl_init();

        if ($handle === false) {
            throw PayPalTransportFailure::forSend($method, $this->pathOf($url), 'curl_init failed');
        }

        curl_setopt_array($handle, [
            CURLOPT_URL            => $url,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headerLines,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT       => $this->readTimeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            // PAY-005 (wave 4): HTTPS-only for every REMOTE host. Plain
            // HTTP is permitted exclusively for LOOPBACK destinations so
            // the mock PayPal HTTP lane (tests/_support/Payment/
            // fake_paypal_http_server.php) can exercise THIS transport,
            // the real cURL code path, over a real socket — remote hosts
            // keep the https-only mask by construction.
            CURLOPT_PROTOCOLS      => self::protocolsFor($url),
            CURLOPT_REDIR_PROTOCOLS => 0,
        ]);

        $responseBody = curl_exec($handle);

        if ($responseBody === false) {
            $errno  = curl_errno($handle);
            $error  = curl_error($handle);
            curl_close($handle);

            throw PayPalTransportFailure::forCurl($method, $this->pathOf($url), $errno, $error);
        }

        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        curl_close($handle);

        return new PayPalHttpResponse($status, (string) $responseBody);
    }

    /**
     * cURL protocol mask: HTTPS always; HTTP additionally ONLY for
     * loopback hosts (127.0.0.0/8, ::1, localhost) — the mock-lane
     * allowance above. Everything else stays https-only by construction.
     */
    private static function protocolsFor(string $url): int
    {
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));

        $isLoopback = $host === '::1'
            || $host === 'localhost'
            || str_starts_with($host, '127.');

        return CURLPROTO_HTTPS | ($isLoopback ? CURLPROTO_HTTP : 0);
    }

    /** Error-safe path fragment for failure messages (no query strings). */
    private function pathOf(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        return $path !== '' ? $path : 'unknown-path';
    }
}
