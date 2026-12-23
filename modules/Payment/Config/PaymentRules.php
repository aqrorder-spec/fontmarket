<?php

declare(strict_types=1);

namespace Modules\Payment\Config;

/**
 * Payment module rules/constants (PAY-001..PAY-007).
 *
 * Provider selection is config/env-driven: outside production the
 * deterministic fake adapter is the DEFAULT (dev/testing lanes; a real
 * adapter id without a matching adapter registration fails loud via
 * GatewayUnavailable). Under production an EMPTY/absent provider FAILS
 * CLOSED instead of silently defaulting to fake — the fake posture can
 * forge payment_succeeded webhooks with a known HMAC secret
 * (ADR-0027, audit PAY-004).
 *
 * @covers PAY-002 PAY-006 (ADR-0027 production posture)
 */
final class PaymentRules
{
    /** Default provider adapter id outside production (env `payment.provider`). */
    public const PROVIDER_DEFAULT = 'fake';

    /**
     * Payment attempt TTL in seconds (24h). TBD: align with the order
     * payment-window policy once Checkout's window lands (PRD §6.6
     * expiry scheduler is owner-deployed).
     */
    public const ATTEMPT_TTL_SECONDS = 86400;

    /** Reconciliation window (PAY-006): attempts older than this are scanned. */
    public const RECONCILE_WINDOW_SECONDS = 3600;

    /** Reconciliation batch ceiling per run (bounded query discipline). */
    public const RECONCILE_BATCH_LIMIT = 100;

    /**
     * Env-overridable provider id (lowercased, default fallback on
     * empty input OUTSIDE production; production fails closed).
     * Adapters are registered in
     * Infrastructure\DatabaseProvider::paymentGateway().
     *
     * @throws \RuntimeException when the provider is empty/absent under
     *         production (ADR-0027 — never silently 'fake' where money
     *         moves)
     */
    public static function provider(): string
    {
        $provider = strtolower(trim((string) env('payment.provider', '')));

        if ($provider !== '') {
            return $provider;
        }

        if (self::bootEnvironment() === 'production') {
            throw new \RuntimeException(
                'payment.provider is required under production (ADR-0027): refusing to resolve an empty '
                . 'provider to the deterministic fake adapter — a forged payment_succeeded webhook would '
                . 'carry a valid HMAC signature. Set payment.provider (ADR-0021: paypal).',
            );
        }

        return self::PROVIDER_DEFAULT;
    }

    /**
     * Raw, NON-throwing provider resolution for the posture guard's
     * reporting basis: returns the effective provider id (defaulting to
     * the fake adapter on empty input) without ever raising, so the
     * guard can render its own fail-closed violation message.
     */
    public static function providerRaw(): string
    {
        $provider = strtolower(trim(self::raw('payment.provider')));

        return $provider !== '' ? $provider : self::PROVIDER_DEFAULT;
    }

    /**
     * Boot-time environment resolution mirroring CodeIgniter\Boot's
     * defineEnvironment() precedence (DotEnv-filled superglobals first,
     * then the process environment), defaulting to production. Works
     * at BOTH boot phases — no CI4 env() helper dependency — so the
     * spark-entry posture guard, route files and adapters share one
     * resolution.
     */
    public static function bootEnvironment(): string
    {
        $environment = $_ENV['CI_ENVIRONMENT'] ?? $_SERVER['CI_ENVIRONMENT'] ?? getenv('CI_ENVIRONMENT');

        if ($environment === false || $environment === null || $environment === '') {
            return 'production';
        }

        return (string) $environment;
    }

    /**
     * Raw environment read (superglobals + process), no framework helper.
     */
    private static function raw(string $key): string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        return $value === false || $value === null ? '' : (string) $value;
    }
}
