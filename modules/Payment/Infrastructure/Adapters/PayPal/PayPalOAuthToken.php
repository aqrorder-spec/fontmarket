<?php

declare(strict_types=1);

namespace Modules\Payment\Infrastructure\Adapters\PayPal;

use Common\Time\Clock;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;

/**
 * PayPal OAuth2 client-credentials token manager (ADR-0021).
 *
 * POST {base}/v1/oauth2/token with HTTP Basic client-id:secret and
 * grant_type=client_credentials; the bearer token is cached per
 * instance with its expires_in window (a small early-expiry margin so
 * a token near the end of its life is never used).
 *
 * Tokens live in-memory only (never persisted, never logged — PRD
 * §14.1 L6). A fresh gateway instance re-authenticates; acceptable
 * for the MVP adapter's request volume and honest about scope.
 */
final class PayPalOAuthToken
{
    private const TOKEN_PATH = '/v1/oauth2/token';

    /** Refresh 60s before nominal expiry (grace margin). */
    private const EXPIRY_MARGIN_SECONDS = 60;

    private ?array $cached = null;

    public function __construct(
        private readonly PayPalEnvironment $environment,
        private readonly PayPalHttpTransport $transport,
        private readonly Clock $clock,
    ) {
    }

    /** @throws GatewayUnavailable transport failure or non-2xx token response */
    public function bearerToken(): string
    {
        $now = $this->clock->now()->getTimestamp();

        if ($this->cached !== null && $now < $this->cached['expiresAt']) {
            return $this->cached['token'];
        }

        $this->environment->assertConfigured();

        $body = 'grant_type=client_credentials';

        $headers = [
            'Authorization' => 'Basic ' . base64_encode($this->environment->clientId . ':' . $this->environment->clientSecret),
            'Content-Type'  => 'application/x-www-form-urlencoded',
        ];

        $response = $this->post(self::TOKEN_PATH, $headers, $body);

        $json = $response->json();

        if ($json === null || ! isset($json['access_token'], $json['expires_in']) || ! is_string($json['access_token'])) {
            throw GatewayUnavailable::forFailure('paypal', 'OAuth token response malformed');
        }

        $expiresIn = (int) $json['expires_in'];

        $this->cached = [
            'token'     => $json['access_token'],
            'expiresAt' => $now + max(0, $expiresIn - self::EXPIRY_MARGIN_SECONDS),
        ];

        return $json['access_token'];
    }

    private function post(string $path, array $headers, string $body): PayPalHttpResponse
    {
        try {
            return $this->transport->send('POST', $this->environment->apiBaseUrl . $path, $headers, $body);
        } catch (PayPalTransportFailure $failure) {
            throw GatewayUnavailable::forFailure('paypal', $failure->getMessage());
        }
    }
}
