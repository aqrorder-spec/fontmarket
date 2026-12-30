<?php

declare(strict_types=1);

namespace Modules\Delivery\Infrastructure;

use Modules\License\Application\Contracts\EntitlementQueryInterface as LicenseEntitlementQueryInterface;

/**
 * License seam resolver for Delivery (STR-008): one guarded bridge to the
 * License module's buyer-scoped entitlement reads
 * (Modules\License\Application\Contracts\EntitlementQueryInterface)
 * registered as the service `entitlementQuery` under
 * Modules\License\Config\Services — mirrors License's own
 * OrderSnapshotProvider (the class_exists guard is here because modules
 * merge in waves and the dependency may be absent at bootstrap time).
 *
 * PHP-level coupling is exactly this file: everything else in Delivery
 * consumes the interface only.
 *
 * @covers STR-008
 */
final class LicenseEntitlementProvider
{
    /** License module services registrar. */
    private const LICENSE_SERVICES = 'Modules\\License\\Config\\Services';

    public static function entitlementQuery(): LicenseEntitlementQueryInterface
    {
        self::assertLicenseServicesRegistered();

        /** @var LicenseEntitlementQueryInterface $query */
        $query = \Modules\License\Config\Services::entitlementQuery();

        return $query;
    }

    /**
     * True when the License module's services registrar is installed.
     */
    public static function licenseModuleInstalled(): bool
    {
        return class_exists(self::LICENSE_SERVICES)
            && method_exists(self::LICENSE_SERVICES, 'entitlementQuery');
    }

    /**
     * Fail loud on resolution (pre-system wiring mistakes), never silently:
     * download authorization without entitlements is not a denial, it is a
     * broken wiring the operator must see.
     */
    private static function assertLicenseServicesRegistered(): void
    {
        if (! self::licenseModuleInstalled()) {
            throw new \RuntimeException(
                'License module not available: Modules\\License\\Config\\Services::entitlementQuery() '
                . 'is not registered; Delivery download authorization (STR-008) reads entitlements '
                . 'through the License module. Install/merge modules/License before enabling Delivery flows.',
            );
        }
    }
}
