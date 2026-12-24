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

        curl_setopt_array($handle, [
            CURLOPT_URL            => $url,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headerLines,
            CURLOPT_POSTFIELDS     => $body,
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
        ]);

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
}
