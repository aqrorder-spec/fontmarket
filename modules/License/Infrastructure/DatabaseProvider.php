<?php

declare(strict_types=1);

namespace Modules\License\Infrastructure;

use Modules\License\Application\Commands\ChangeEntitlementStatus;
use Modules\License\Application\Commands\IssueEntitlementsForOrder;
use Modules\License\Application\Contracts\EntitlementQueryInterface;
use Modules\License\Application\Contracts\LicenseOptionQueryInterface;
use Modules\License\Application\Contracts\LicenseReceiptQueryInterface;
use Modules\License\Application\Queries\EntitlementQuery;
use Modules\License\Application\Queries\LicenseOptionQuery;
use Modules\License\Application\Queries\LicenseReceiptQuery;
use Modules\License\Domain\Contracts\EntitlementRepositoryInterface;
use Modules\License\Domain\Contracts\LicenseSnapshotRepositoryInterface;
use Modules\License\Domain\Contracts\LicenseTemplateRepositoryInterface;
use Modules\License\Infrastructure\Models\EntitlementsModel;
use Modules\License\Infrastructure\Models\LicenseSnapshotsModel;
use Modules\License\Infrastructure\Models\LicenseTemplatesModel;
use Modules\License\Infrastructure\Repositories\EntitlementRepository;
use Modules\License\Infrastructure\Repositories\LicenseSnapshotRepository;
use Modules\License\Infrastructure\Repositories\LicenseTemplateRepository;

/**
 * Infrastructure provider for the License module's DB-bound services
 * (LIC-001 + LIC-003..006): models, repositories, query services, and the
 * entitlement commands.
 *
 * The module's Config\Services registry defers to this provider through
 * lazy factories, so no database connection is opened at registration
 * time (pre_system must stay side-effect light — ARCHITECTURE.md §2).
 *
 * Fresh instances per call: CI4 models are stateful (temp overrides,
 * validation state), while the underlying connection stays shared via the
 * configured default database group ('tests' under the testing environment).
 *
 * The Order seam is resolved through OrderSnapshotProvider (guarded
 * class_exists bridge to the frozen Modules\Order\Config\Services
 * factories) — commands consume the Order interfaces only.
 *
 * @covers LIC-001 LIC-003 LIC-004 LIC-005 LIC-006
 */
final class DatabaseProvider
{
    public static function licenseTemplatesModel(): LicenseTemplatesModel
    {
        return new LicenseTemplatesModel();
    }

    public static function licenseTemplateRepository(): LicenseTemplateRepositoryInterface
    {
        return new LicenseTemplateRepository(self::licenseTemplatesModel());
    }

    public static function licenseOptionQuery(): LicenseOptionQueryInterface
    {
        return new LicenseOptionQuery(self::licenseTemplateRepository());
    }

    // ----------------------------------------------------------------
    // License part 3 (LIC-003..006)
    // ----------------------------------------------------------------

    public static function licenseSnapshotsModel(): LicenseSnapshotsModel
    {
        return new LicenseSnapshotsModel();
    }

    public static function entitlementsModel(): EntitlementsModel
    {
        return new EntitlementsModel();
    }

    public static function licenseSnapshotRepository(): LicenseSnapshotRepositoryInterface
    {
        return new LicenseSnapshotRepository(
            self::licenseSnapshotsModel(),
            service('clock'),
        );
    }

    public static function entitlementRepository(): EntitlementRepositoryInterface
    {
        return new EntitlementRepository(
            self::entitlementsModel(),
            self::licenseSnapshotRepository(),
        );
    }

    public static function entitlementQuery(): EntitlementQueryInterface
    {
        return new EntitlementQuery(self::entitlementsModel());
    }

    public static function licenseReceiptQuery(): LicenseReceiptQueryInterface
    {
        return new LicenseReceiptQuery(self::entitlementsModel());
    }

    public static function issueEntitlements(): IssueEntitlementsForOrder
    {
        return new IssueEntitlementsForOrder(
            OrderSnapshotProvider::orderSnapshotQuery(),
            OrderSnapshotProvider::orderStatusMutation(),
            self::entitlementRepository(),
            service('outbox'),
            service('auditWriter'),
            service('clock'),
        );
    }

    public static function changeEntitlementStatus(): ChangeEntitlementStatus
    {
        return new ChangeEntitlementStatus(
            self::entitlementRepository(),
            service('outbox'),
            service('auditWriter'),
            service('clock'),
        );
    }
}
