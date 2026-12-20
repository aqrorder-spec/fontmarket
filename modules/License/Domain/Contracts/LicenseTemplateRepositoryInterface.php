<?php

declare(strict_types=1);

namespace Modules\License\Domain\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\License\Domain\Entities\LicenseTemplate;

/**
 * Persistence contract for platform-approved license templates (LIC-001).
 *
 * Implemented in Infrastructure with an explicit-select CI4 repository; the
 * Domain owns the contract only (ARCHITECTURE.md layering).
 *
 * @covers LIC-001
 */
interface LicenseTemplateRepositoryInterface
{
    /**
     * Bounded, sorted listing for the admin surface.
     *
     * @return PageResult<LicenseTemplate>
     */
    public function list(PageRequest $pageRequest, bool $includeInactive = false): PageResult;

    /** @return list<LicenseTemplate> active templates only (cross-module seam). */
    public function listActive(): array;

    public function findById(int $id): ?LicenseTemplate;

    /**
     * Batch read by primary keys (ERN-4 detail-page budget): one
     * statement, ordered by id. Absent ids are omitted; an empty id list
     * performs no query.
     *
     * @param list<int> $ids
     *
     * @return list<LicenseTemplate>
     */
    public function findMany(array $ids): array;

    public function findByName(string $name): ?LicenseTemplate;

    public function findBySlug(string $slug): ?LicenseTemplate;

    /** Uniqueness probe; $ignoreId excludes the row itself during updates. */
    public function nameExists(string $name, ?int $ignoreId = null): bool;

    /** Uniqueness probe; $ignoreId excludes the row itself during updates. */
    public function slugExists(string $slug, ?int $ignoreId = null): bool;

    /** Persist a new template; returns the generated id. */
    public function insert(LicenseTemplate $template): int;

    /** Persist changes to an existing template (including deactivation). */
    public function update(LicenseTemplate $template): void;
}
