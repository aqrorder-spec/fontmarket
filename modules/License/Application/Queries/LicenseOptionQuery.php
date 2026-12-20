<?php

declare(strict_types=1);

namespace Modules\License\Application\Queries;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\License\Application\Contracts\LicenseOptionQueryInterface;
use Modules\License\Application\DTO\LicenseTemplateSummary;
use Modules\License\Domain\Contracts\LicenseTemplateRepositoryInterface;

/**
 * Read side over platform-approved license templates (LIC-001).
 *
 * Implements the frozen cross-module LicenseOptionQueryInterface (template
 * reads for future Catalog part-2 consumption) and, additionally, the
 * admin-local listing used by AdminTemplatesController. The interface stays
 * small on purpose; these admin extras are concrete-class surface only.
 *
 * Read-only: no authorization gate here — the controller enforces
 * ADMIN_SETTINGS_MANAGE for the admin surface, and cross-module callers
 * (Catalog part 2) read template summaries without a permission of their
 * own (PRD §8.3 read contract).
 *
 * @covers LIC-001
 */
final class LicenseOptionQuery implements LicenseOptionQueryInterface
{
    public function __construct(private readonly LicenseTemplateRepositoryInterface $templates)
    {
    }

    public function listActive(): array
    {
        return array_map(
            static fn ($template): LicenseTemplateSummary => LicenseTemplateSummary::fromTemplate($template),
            $this->templates->listActive(),
        );
    }

    public function find(int $id): ?LicenseTemplateSummary
    {
        $template = $this->templates->findById($id);

        return $template === null ? null : LicenseTemplateSummary::fromTemplate($template);
    }

    public function findMany(array $ids): array
    {
        $summaries = [];

        foreach ($this->templates->findMany($ids) as $template) {
            $summary = LicenseTemplateSummary::fromTemplate($template);
            $summaries[$summary->id] = $summary;
        }

        return $summaries;
    }

    /**
     * Admin listing with bounded, allowlisted pagination. Default scope is
     * active-only; includeInactive=true adds deactivated rows so admins keep
     * full visibility of platform config (records are never deleted).
     *
     * @return PageResult<LicenseTemplateSummary>
     */
    public function listForAdmin(PageRequest $pageRequest, bool $includeInactive = false): PageResult
    {
        $page = $this->templates->list($pageRequest, $includeInactive);

        return new PageResult(
            array_map(
                static fn ($template): LicenseTemplateSummary => LicenseTemplateSummary::fromTemplate($template),
                $page->items,
            ),
            $page->page,
            $page->perPage,
            $page->total,
        );
    }
}
