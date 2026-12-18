<?php

declare(strict_types=1);

namespace Modules\License\Application\Contracts;

use Modules\License\Application\DTO\LicenseTemplateSummary;

/**
 * Cross-module read contract over platform-approved license templates
 * (LIC-001; PRD §8.3: reads across modules go through explicit Query
 * Contracts — Catalog part 2 and beyond consume this seam).
 *
 * Kept intentionally SMALL: template reads only. License part 2
 * (product_license_options, lands with the Catalog branch) will extend this
 * seam with product-scoped option+price reads (e.g. listForProduct), and part
 * 3 will add EntitlementQuery. Adding methods later is backward-compatible;
 * changing these signatures is not — treat as frozen surface.
 *
 * @covers LIC-001
 */
interface LicenseOptionQueryInterface
{
    /**
     * Active, platform-approved templates only (deactivated templates never
     * surface for new product configuration; existing snapshots are part 3).
     *
     * @return list<LicenseTemplateSummary>
     */
    public function listActive(): array;

    /**
     * Single template lookup by id; null when absent (callers render 404-ish
     * behavior, never exceptions, on the read path).
     */
    public function find(int $id): ?LicenseTemplateSummary;
}
