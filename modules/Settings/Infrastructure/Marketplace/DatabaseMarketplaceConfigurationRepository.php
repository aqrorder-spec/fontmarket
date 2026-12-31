<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Marketplace;

use Modules\Settings\Domain\Contracts\MarketplaceConfigurationRepositoryInterface;
use Modules\Settings\Domain\OperatingMode\ActiveMarketplaceConfiguration;

/**
 * The marketplace-configuration persistence port (MOM-02 tables):
 * the ACTIVE settings row plus its current approved overrides, read for
 * every resolver/guard decision. The registry never touches the
 * database (SSOT §6.1: keep the capability registry in code).
 *
 * @covers MOM-02
 */
final class DatabaseMarketplaceConfigurationRepository implements MarketplaceConfigurationRepositoryInterface
{
    public function findActive(string $marketplaceKey): ?ActiveMarketplaceConfiguration
    {
        $row = db()->table('marketplace_settings')
            ->where('marketplace_key', $marketplaceKey)
            ->where('status', 'ACTIVE')
            ->orderBy('id', 'ASC')
            ->get()
            ->getFirstRow('array');

        if ($row === null) {
            return null;
        }

        $overrides = db()->table('marketplace_capability_overrides')
            ->where('marketplace_setting_id', (int) $row['id'])
            ->get()
            ->getResultArray();

        return ActiveMarketplaceConfiguration::fromRows($row, $overrides);
    }
}
