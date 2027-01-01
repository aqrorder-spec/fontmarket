<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Marketplace;

use Common\Cache\CacheAside;
use Common\Cache\CacheNamespaces;
use Modules\Settings\Domain\Contracts\MarketplaceConfigurationRepositoryInterface;
use Modules\Settings\Domain\OperatingMode\ActiveMarketplaceConfiguration;

/**
 * The hot-read caching decorator over the marketplace-configuration
 * repository (MOM-07 — the SSOT §10 "version-aware keys" over the repo's
 * own cache-aside generation scheme): the ACTIVE configuration's row +
 * override arrays are cached under the `marketplace` namespace, whose
 * generation is bumped by every publication (the publisher/executor
 * post-commit) and re-bumped by the outbox consumer on the published
 * events — so a cached entry only ever survives between publications,
 * with the 60 s TTL as the missed-write ceiling.
 *
 * Scope (the SSOT's own rules):
 *   - the CONFIGURATION is cached, never actor authorization decisions —
 *     decisions recompute from the cached config per call;
 *   - a missing configuration (null) is NEVER cached — the fail-closed
 *     configMissing refusal re-runs the read every call;
 *   - the CRITICAL paths (publisher, the transition machine, the
 *     executor) bind the UNDECORATED repository — fresh reads + the
 *     fail-closed CAS (A-13's "fail closed for critical action"); this
 *     decorator is bound only to the hot read seams (resolver, provider,
 *     navigation).
 *
 * @covers MOM-07
 */
final class CachedMarketplaceConfigurationRepository implements MarketplaceConfigurationRepositoryInterface
{
    public function __construct(
        private readonly MarketplaceConfigurationRepositoryInterface $inner,
    ) {
    }

    public function findActive(string $marketplaceKey): ?ActiveMarketplaceConfiguration
    {
        $cached = CacheAside::remember(
            CacheNamespaces::MARKETPLACE,
            'active-config:' . $marketplaceKey,
            function () use ($marketplaceKey): ?array {
                $active = $this->inner->findActive($marketplaceKey);

                // A missing configuration is never cached (the loader
                // returns null → remember() bypasses the store): the
                // fail-closed refusal re-runs the read every call.
                if ($active === null) {
                    return null;
                }

                // ViewModel-safe arrays only (the cache contract): the
                // settings row + the override rows.
                return $this->toArrays($active);
            },
        );

        if (! is_array($cached)) {
            return null;
        }

        return $this->fromArrays($cached);
    }

    /**
     * @return array{row: array<string, mixed>, overrides: list<array<string, mixed>>}
     */
    private function toArrays(ActiveMarketplaceConfiguration $active): array
    {
        $overrides = [];

        foreach ($active->overrides as $override) {
            $overrides[] = [
                'capability_key' => $override->capabilityKey,
                'enabled'        => $override->enabled ? 1 : 0,
                'reason'         => $override->reason,
                'config_version' => $override->configVersion,
            ];
        }

        return [
            'row' => [
                'id'                    => $active->id,
                'marketplace_key'       => $active->marketplaceKey,
                'scope_type'            => $active->scopeType,
                'scope_key'            => $active->scopeKey,
                'operating_mode'       => $active->operatingMode->value,
                'active_config_version' => $active->activeConfigVersion,
                'status'               => $active->status,
                // The create/update timestamps are irrelevant to decisions.
                'created_at' => null,
                'updated_at' => null,
            ],
            'overrides' => $overrides,
        ];
    }

    /**
     * @param array{row: array<string, mixed>, overrides: list<array<string, mixed>>} $cached
     */
    private function fromArrays(array $cached): ActiveMarketplaceConfiguration
    {
        return ActiveMarketplaceConfiguration::fromRows($cached['row'], $cached['overrides']);
    }
}
