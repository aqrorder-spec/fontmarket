<?php

declare(strict_types=1);

namespace Modules\Settings\Application\OperatingMode;

use Common\Contracts\OperatingModeProviderInterface;
use Common\Marketplace\CapabilityException;
use Common\Marketplace\MarketplaceKeys;
use Common\Marketplace\OperatingMode;
use Modules\Settings\Domain\Contracts\MarketplaceConfigurationRepositoryInterface;
use Modules\Settings\Domain\OperatingMode\ActiveMarketplaceConfiguration;

/**
 * The operating-mode provider (MOM-03, SSOT §7.1): the current mode and
 * active configuration version for navigation/projection consumers
 * (MOM-04+). Fails closed when no active configuration exists.
 *
 * @covers MOM-03
 */
final class ProvideOperatingMode implements OperatingModeProviderInterface
{
    public function __construct(
        private readonly MarketplaceConfigurationRepositoryInterface $configurations,
    ) {
    }

    public function current(string $marketplaceKey): OperatingMode
    {
        return $this->configuration($marketplaceKey)->operatingMode;
    }

    public function currentVersion(string $marketplaceKey): int
    {
        return $this->configuration($marketplaceKey)->activeConfigVersion;
    }

    private function configuration(string $marketplaceKey): ActiveMarketplaceConfiguration
    {
        $configuration = $this->configurations->findActive($marketplaceKey);

        if ($configuration === null) {
            throw CapabilityException::configMissing($marketplaceKey);
        }

        return $configuration;
    }
}
