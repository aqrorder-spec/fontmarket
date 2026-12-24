<?php

declare(strict_types=1);

namespace Tests\Support\Payment;

use Modules\Payment\Infrastructure\Adapters\PayPal\PayPalHttpTransport;
use Modules\Payment\Infrastructure\Adapters\PayPal\PayPalHttpResponse;

/**
 * Test-only transport decorator: keeps the adapter's configured HTTPS
 * PayPal origin (the P2-FIN-RR-11 trust anchor) intact while routing the
 * actual socket call to the loopback mock server. The real cURL transport
 * underneath is still exercised over a real socket.
 */
final class LoopbackPayPalHttpTransport implements PayPalHttpTransport
{
    public function __construct(
        private readonly PayPalHttpTransport $inner,
        private readonly string $loopbackBaseUrl,
    ) {
    }

    public function send(string $method, string $url, array $headers, string $body): PayPalHttpResponse
    {
        $path  = (string) parse_url($url, PHP_URL_PATH);
        $query = parse_url($url, PHP_URL_QUERY);

        return $this->inner->send(
            $method,
            $this->loopbackBaseUrl . $path . ($query !== null && $query !== '' ? '?' . $query : ''),
            $headers,
            $body,
        );
    }
}
