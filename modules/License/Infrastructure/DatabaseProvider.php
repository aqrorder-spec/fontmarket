<?php

declare(strict_types=1);

namespace Modules\License\Infrastructure;

use Modules\License\Application\Contracts\LicenseOptionQueryInterface;
use Modules\License\Application\Queries\LicenseOptionQuery;
use Modules\License\Domain\Contracts\LicenseTemplateRepositoryInterface;
use Modules\License\Infrastructure\Models\LicenseTemplatesModel;
use Modules\License\Infrastructure\Repositories\LicenseTemplateRepository;

/**
 * Infrastructure provider for the License module's DB-bound services
 * (LIC-001): models, repositories, and query services.
 *
 * The module's Config\Services registry defers to this provider through
 * lazy factories, so no database connection is opened at registration
 * time (pre_system must stay side-effect light — ARCHITECTURE.md §2).
 *
 * Fresh instances per call: CI4 models are stateful (temp overrides,
 * validation state), while the underlying connection stays shared via the
 * configured default database group ('tests' under the testing environment).
 *
 * @covers LIC-001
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
}
