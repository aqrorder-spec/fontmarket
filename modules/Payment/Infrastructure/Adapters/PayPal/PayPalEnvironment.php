<?php

declare(strict_types=1);

namespace Modules\Payment\Infrastructure\Adapters\PayPal;

use Modules\Payment\Domain\Exceptions\GatewayUnavailable;

/**
 * PayPal environment configuration (ADR-0021; DEC-006 = PayPal,
 * owner-confirmed 2026-12-22).
 *
 * Names only — values come from the runtime environment, NEVER from
 * source control:
 *   - payment.paypal.clientId      (secret — REST app client id)
 *   - payment.paypal.clientSecret  (secret — REST app secret)
 *   - payment.paypal.webhookId     (secret-ish — webhook endpoint id
 *                                    from the developer portal; required
 *                                    for signature verification)
 *   - payment.paypal.apiBaseUrl    (NON-secret; default = SANDBOX
 *                                    https://api-m.sandbox.paypal.com —
 *                                    live is an explicit owner change to
 *                                    https://api-m.paypal.com, so an
 *                                    accidental live posture cannot
 *                                    happen by omission)
 *
 * The DEFAULT sandbox base URL is the deliberate safe choice: sandbox
 * verification is CI/testable with sandbox credentials, live
 * verification is owner-side and must be explicit.
 */
final class PayPalEnvironment
{
    public const SANDBOX_BASE_URL = 'https://api-m.sandbox.paypal.com';

    public const LIVE_BASE_URL = 'https://api-m.paypal.com';

    public function __construct(
        public readonly string $apiBaseUrl,
        public readonly string $clientId,
        public readonly string $clientSecret,
        public readonly string $webhookId,
    ) {
    }

    /**
     * Read the environment (CI4 env() convention). Empty clientId/
     * clientSecret/webhookId is an UNCONFIGURED adapter — resolved
     * lazily, so a missing configuration fails loud at the first use
     * (fail-closed) instead of poisoning boot.
     */
    public static function fromEnvironment(): self
    {
        return new self(
            apiBaseUrl: self::normalizedBase((string) env('payment.paypal.apiBaseUrl', self::SANDBOX_BASE_URL)),
            clientId: trim((string) env('payment.paypal.clientId', '')),
            clientSecret: trim((string) env('payment.paypal.clientSecret', '')),
            webhookId: trim((string) env('payment.paypal.webhookId', '')),
        );
    }

    /** Sandbox posture (non-secret, observable from configuration). */
    public function isSandbox(): bool
    {
        return str_starts_with($this->apiBaseUrl, 'https://api-m.sandbox.')
            || str_starts_with($this->apiBaseUrl, 'https://api.sandbox.');
    }

    /** Fail-closed completeness check (credentials NAMES only in the error). */
    public function assertConfigured(): void
    {
        $missing = [];

        if ($this->clientId === '') {
            $missing[] = 'payment.paypal.clientId';
        }

        if ($this->clientSecret === '') {
            $missing[] = 'payment.paypal.clientSecret';
        }

        if ($this->webhookId === '') {
            $missing[] = 'payment.paypal.webhookId';
        }

        if ($missing !== []) {
            throw GatewayUnavailable::forProvider(
                'paypal (unconfigured: ' . implode(', ', $missing) . ' — set the environment values; secrets never live in source control)',
            );
        }
    }

    public function withCredentials(string $clientId, string $clientSecret, string $webhookId): self
    {
        return new self($this->apiBaseUrl, $clientId, $clientSecret, $webhookId);
    }

    private static function normalizedBase(string $base): string
    {
        $trimmed = rtrim(trim($base), '/');

        return $trimmed !== '' ? $trimmed : self::SANDBOX_BASE_URL;
    }
}
