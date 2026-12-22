<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Storage;

/**
 * S3 transport seam (ADR-0022): ONE method — send(method, absolute url,
 * headers, body) -> {status, body}. The production implementation is
 * cURL (TLS verification ON, timeouts, no redirects); adapter tests
 * script responses through a fake (MOCK lanes — they prove request
 * shapes/response mappings, never live connectivity; S3 verification
 * with real credentials is owner-side work).
 *
 * @param array<string, string> $headers
 */
interface S3HttpTransport
{
    /** @throws S3TransportFailure transport-level failure (connect/TLS/timeout) */
    public function send(string $method, string $url, array $headers, string $body): S3HttpResponse;
}
