<?php

declare(strict_types=1);

namespace Modules\Payment\Config;

/**
 * Payment module rules/constants (PAY-001..PAY-007).
 *
 * Provider selection is config/env-driven with the DEC-006 TBD
 * posture: the default is the deterministic fake adapter until the
 * provider decision is ratified; a real adapter id without a matching
 * adapter registration fails loud (GatewayUnavailable) rather than
 * silently degrading.
 *
 * @covers PAY-002 PAY-006
 */
final class PaymentRules
{
    /** Default provider adapter id (DEC-006 TBD; env `payment.provider`). */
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
     * empty input). Adapters are registered in
     * Infrastructure\DatabaseProvider::paymentGateway().
     */
    public static function provider(): string
    {
        $provider = strtolower(trim((string) env('payment.provider', self::PROVIDER_DEFAULT)));

        return $provider !== '' ? $provider : self::PROVIDER_DEFAULT;
    }
}
