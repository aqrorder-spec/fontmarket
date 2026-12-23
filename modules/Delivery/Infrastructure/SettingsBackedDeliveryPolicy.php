<?php

declare(strict_types=1);

namespace Modules\Delivery\Infrastructure;

use Modules\Delivery\Application\Contracts\DeliveryPolicyInterface;
use Modules\Delivery\Config\DeliveryRules;
use Modules\Settings\Application\Contracts\SettingsServiceInterface;
use Modules\Settings\Config\Services as SettingsServices;
use Throwable;

/**
 * SET-001 (wave 4): the settings-backed delivery policy — the live
 * enforcement of Marketplace.downloadAttemptLimit and
 * Marketplace.downloadUrlTtlSeconds (PRD §13.2), replacing the frozen
 * DeliveryRules constants (which remain the documented fallbacks and the
 * module's TBD posture markers).
 *
 * Reads go through the Settings module's typed service (cache-aside over
 * the store, invalidated on write — the documented dynamic-settings
 * posture, ADR-0018). The catalog's write-side validation is the
 * authoritative bounds guard; the read side clamps defensively anyway
 * (a drifted row can never widen the TTL window or cap beyond bounds).
 *
 * Fallback posture: when the Settings module cannot answer (registrar
 * absent in an edge bootstrap, store failure), the DeliveryRules
 * constants apply — a settings outage degrades to the documented
 * defaults, never to a hard failure of the download path.
 */
final class SettingsBackedDeliveryPolicy implements DeliveryPolicyInterface
{
    /** Catalog bounds (SettingsCatalog: min 0 / max none for the limit; 30..3600 for the TTL). */
    private const TTL_FLOOR_SECONDS = 30;

    private const TTL_CEILING_SECONDS = 3600;

    public function __construct(
        /** Injected seam wins (unit lanes); production resolves the module service lazily. */
        private readonly ?SettingsServiceInterface $injected = null,
    ) {
    }

    public function downloadAttemptLimit(): int
    {
        $limit = $this->settings()?->downloadAttemptLimit();

        if ($limit === null) {
            return DeliveryRules::DOWNLOAD_ATTEMPT_LIMIT;
        }

        // Settings semantics: 0 = uncapped (catalog default); positive N =
        // cap. Negative values cannot be persisted (catalog min 0) —
        // mapped defensively to the uncapped value regardless.
        return $limit >= 0 ? $limit : 0;
    }

    public function downloadUrlTtlSeconds(): int
    {
        $ttl = $this->settings()?->downloadUrlTtlSeconds();

        if ($ttl === null || $ttl <= 0) {
            return DeliveryRules::DOWNLOAD_TTL_SECONDS;
        }

        // Read-side clamp to the catalog bounds (write-side validation is
        // authoritative; this is drift defense only).
        return max(self::TTL_FLOOR_SECONDS, min(self::TTL_CEILING_SECONDS, $ttl));
    }

    private function settings(): ?SettingsServiceInterface
    {
        if ($this->injected !== null) {
            return $this->injected;
        }

        try {
            return SettingsServices::settingsService();
        } catch (Throwable $failure) {
            log_message(
                'error',
                '[delivery] settings-backed policy could not resolve the Settings service; DeliveryRules defaults apply: {msg}',
                ['msg' => $failure->getMessage()],
            );

            return null;
        }
    }
}
