<?php

declare(strict_types=1);

namespace Modules\Delivery\Application\Contracts;

/**
 * Delivery download policy seam (SET-001 wave 4; PRD §13.2
 * Marketplace.downloadAttemptLimit / Marketplace.downloadUrlTtlSeconds).
 *
 * The persisted runtime settings become ENFORCED policy: grants are
 * issued with the configured TTL and capped at the configured attempt
 * limit, read through this seam at EXECUTION time (a dynamic setting
 * change takes effect without a process restart — the read lane's
 * cache-aside invalidation is the documented posture, ADR-0018).
 *
 * Domain contract owned by Delivery; the default implementation
 * (Infrastructure\SettingsBackedDeliveryPolicy) resolves the Settings
 * module's public service — the same guarded-bridge discipline the
 * PaymentProvider bridges use. Fixed-value doubles serve the unit
 * lanes.
 */
interface DeliveryPolicyInterface
{
    /**
     * Marketplace.downloadAttemptLimit: positive N = cap N downloads per
     * entitlement per rolling 24h; 0 = uncapped (catalog default).
     */
    public function downloadAttemptLimit(): int;

    /**
     * Marketplace.downloadUrlTtlSeconds: signed-URL/grant lifetime,
     * bounded 30..3600 by the catalog (SettingsCatalog validation).
     */
    public function downloadUrlTtlSeconds(): int;
}
