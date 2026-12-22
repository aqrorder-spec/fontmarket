<?php

declare(strict_types=1);

namespace Modules\Engagement\Infrastructure;

use Modules\Engagement\Application\Contracts\ReviewEligibilityQueryInterface;
use Modules\Engagement\Application\DTO\ReviewEligibilityResult;
use Modules\License\Application\Contracts\EntitlementQueryInterface as LicenseEntitlementQueryInterface;

/**
 * License seam resolver for Engagement review eligibility (ADR-0026 §2):
 * one guarded bridge to the License module's buyer-scoped entitlement
 * reads (Modules\License\Application\Contracts\
 * EntitlementQueryInterface::findActiveForProduct) registered as the
 * service `entitlementQuery` under Modules\License\Config\Services —
 * mirrors Delivery's LicenseEntitlementProvider (the class_exists guard
 * is here because modules merge in waves and the dependency may be
 * absent at bootstrap time).
 *
 * PHP-level coupling is exactly this file: everything else in Engagement
 * consumes the Engagement-side ReviewEligibilityQueryInterface only.
 * There is NO fake entitlement implementation in production — a missing
 * License module is a loud wiring failure, never a silent "eligible".
 *
 * @covers ENG-001
 */
final class LicenseReviewEligibilityQuery implements ReviewEligibilityQueryInterface
{
    /** License module services registrar. */
    private const LICENSE_SERVICES = 'Modules\\License\\Config\\Services';

    public function check(int $buyerId, int $productId): ReviewEligibilityResult
    {
        self::assertLicenseServicesRegistered();

        /** @var LicenseEntitlementQueryInterface $query */
        $query = \Modules\License\Config\Services::entitlementQuery();

        $entitlement = $query->findActiveForProduct($buyerId, $productId);

        return $entitlement === null
            ? ReviewEligibilityResult::noActiveEntitlement()
            : ReviewEligibilityResult::eligible($entitlement->id);
    }

    /**
     * True when the License module's services registrar is installed
     * (wiring probe for diagnostics/boot checks).
     */
    public static function licenseModuleInstalled(): bool
    {
        return class_exists(self::LICENSE_SERVICES)
            && method_exists(self::LICENSE_SERVICES, 'entitlementQuery');
    }

    /**
     * Fail loud on resolution (pre-system wiring mistakes), never
     * silently: review eligibility without entitlements is not a
     * refusal, it is a broken wiring the operator must see.
     */
    private static function assertLicenseServicesRegistered(): void
    {
        if (! self::licenseModuleInstalled()) {
            throw new \RuntimeException(
                'License module not available: Modules\\License\\Config\\Services::entitlementQuery() '
                . 'is not registered; Engagement review eligibility (ENG) reads verified purchases '
                . 'through the License entitlement seam. Install/merge modules/License before enabling '
                . 'Engagement review flows.',
            );
        }
    }
}
