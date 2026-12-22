<?php

declare(strict_types=1);

namespace Modules\Payment\Infrastructure\Adapters\PayPal;

/**
 * Transport seam between the PayPal adapter and PayPal's REST API
 * (ADR-0021, session 15 — owner decision DEC-006: PayPal).
 *
 * ONE method: send(method, absolute url, headers, body) -> response.
 * The adapter composes every PayPal call through this seam; the
 * production implementation is cURL-based (CurlPayPalHttpTransport,
 * TLS verification ON, no redirects, connect+read timeouts), and tests
 * script responses through a fake transport (labeled MOCK tests — they
 * prove request/response CONTRACTS, never live connectivity; sandbox
 * verification is owner-side per docs/audit/EXTERNAL-INTEGRATION-PLAN.md).
 *
 * Headers are name => value strings; exactly one value per name (the
 * adapter only sends flat headers, PayPal REST needs nothing fancier).
 *
 * @param array<string, string> $headers
 */
interface PayPalHttpTransport
{
    /**
     * @throws PayPalTransportFailure transport-level failure (connect/TLS/timeout)
     */
    public function send(string $method, string $url, array $headers, string $body): PayPalHttpResponse;
}
