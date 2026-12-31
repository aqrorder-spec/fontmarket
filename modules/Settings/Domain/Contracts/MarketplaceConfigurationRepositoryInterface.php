<?php

declare(strict_types=1);

namespace Modules\Settings\Domain\Contracts;

use Modules\Settings\Domain\OperatingMode\ActiveMarketplaceConfiguration;

/**
 * Persistence port for the marketplace operating-mode configuration
 * (implemented by Infrastructure/Marketplace). The capability REGISTRY is
 * code-defined and never crosses this boundary (SSOT §6.1).
 */
interface MarketplaceConfigurationRepositoryInterface
{
    /**
     * The active configuration for a marketplace scope, or null when no
     * active row exists (the MOM-02 migration seeds v1 — null is an
     * invariant breach, callers fail closed on it).
     */
    public function findActive(string $marketplaceKey): ?ActiveMarketplaceConfiguration;
}
