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

    /**
     * Batch lookup by ids for detail projections (ERN-4): ONE repository
     * read for the whole id set, keyed by template id. Absent ids are
     * simply omitted from the result (callers render null, mirroring
     * find()); an empty id list performs no repository read at all.
     *
     * Consumers with per-option fan-out MUST use this instead of calling
     * find() in a loop (external audit P1-1).
     *
     * @param list<int> $ids
     *
     * @return array<int, LicenseTemplateSummary>
     */
    public function findMany(array $ids): array;
}
