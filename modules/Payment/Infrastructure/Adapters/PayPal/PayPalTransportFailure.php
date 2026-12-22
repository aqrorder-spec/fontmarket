<?php

declare(strict_types=1);

namespace Modules\Payment\Infrastructure\Adapters\PayPal;

use RuntimeException;

/**
 * PayPal transport failure (TLS/connect/timeout/HTTP-level failure of
 * the transport itself). The gateway maps this to GatewayUnavailable —
 * fail-closed, never a fabricated provider answer.
 */
final class PayPalTransportFailure extends RuntimeException
{
    public static function forSend(string $method, string $url, string $reason): self
    {
        // No query strings, no auth headers, no bodies in the message —
        // URLs are adapter-internal base paths only.
        return new self(sprintf('PayPal %s request failed (%s): %s', $method, $url, $reason));
    }

    public static function forCurl(string $method, string $url, int $errno, string $error): self
    {
        return new self(sprintf(
            'PayPal %s request failed (curl %d): %s',
            $method,
            $errno,
            $error,
        ));
    }
}
