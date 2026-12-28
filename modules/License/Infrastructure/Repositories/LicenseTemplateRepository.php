<?php

declare(strict_types=1);

namespace Modules\License\Infrastructure\Repositories;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\License\Domain\Contracts\LicenseTemplateRepositoryInterface;
use Modules\License\Domain\Entities\LicenseTemplate;
use Modules\License\Infrastructure\Models\LicenseTemplatesModel;

/**
 * CI4 query-builder repository for license_templates (LIC-001).
 *
 * Every read uses an EXPLICIT column projection (PRD §27.2 rule 3 /
 * PERF-DATA-02 — no SELECT * on known read paths) and bounded pagination
 * with a deterministic id tie-breaker. Writes go through the model's
 * allowed-field protection + timestamps.
 *
 * @covers LIC-001
 */
final class LicenseTemplateRepository implements LicenseTemplateRepositoryInterface
{
    /** Explicit projection: never SELECT * (PRD §27.2). */
    private const PROJECTION = 'id, name, slug, description, desktop_limit, webfont_limit, '
        . 'app_limit, epub_limit, server_limit, broadcast_limit, is_active, created_at, updated_at';

    /** Sort allowlist -> column map (controller validated before this layer). */
    private const SORT_COLUMNS = [
        'name' => 'name',
        'id'   => 'id',
    ];

    public function __construct(private readonly LicenseTemplatesModel $model)
    {
    }

    public function list(PageRequest $pageRequest, bool $includeInactive = false): PageResult
    {
        $column = self::SORT_COLUMNS[$pageRequest->sort] ?? null;

        if ($column === null) {
            throw new \InvalidArgumentException(sprintf('Sort "%s" is not allowed.', $pageRequest->sort));
        }

        $where = $includeInactive ? [] : ['is_active' => 1];

        $total = $this->countRows($where);

        $builder = $this->model->builder();
        $builder->select(self::PROJECTION);

        foreach ($where as $field => $value) {
            $builder->where($field, $value);
        }

        $builder
            ->orderBy($column, 'ASC')
            ->orderBy('id', 'ASC')
            ->limit($pageRequest->perPage, $pageRequest->offset());

        $rows = $builder->get()->getResultArray();

        $items = array_map(
            static fn (array $row): LicenseTemplate => LicenseTemplate::fromRow($row),
            $rows,
        );

        return new PageResult($items, $pageRequest->page, $pageRequest->perPage, $total);
    }

    public function listActive(): array
    {
        $builder = $this->model->builder();
        $rows = $builder
            ->select(self::PROJECTION)
            ->where('is_active', 1)
            ->orderBy('name', 'ASC')
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): LicenseTemplate => LicenseTemplate::fromRow($row),
            $rows,
        );
    }

    public function findById(int $id): ?LicenseTemplate
    {
        /** @var LicenseTemplate|null $template entity via model returnType + reconstruct() seam */
        $template = $this->model->find($id);

        return $template instanceof LicenseTemplate ? $template : null;
    }

    public function findMany(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));

        $rows = $this->model->builder()
            ->select(self::PROJECTION)
            ->whereIn('id', $ids)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): LicenseTemplate => LicenseTemplate::fromRow($row),
            $rows,
        );
    }

    public function findByName(string $name): ?LicenseTemplate
    {
        return $this->findOneBy('name', $name);
    }

    public function findBySlug(string $slug): ?LicenseTemplate
    {
        return $this->findOneBy('slug', $slug);
    }

    public function nameExists(string $name, ?int $ignoreId = null): bool
    {
        $builder = $this->model->builder();
        $builder->where('name', $name);

        if ($ignoreId !== null) {
            $builder->where('id !=', $ignoreId);
        }

        return $builder->limit(1)->countAllResults() > 0;
    }

    public function slugExists(string $slug, ?int $ignoreId = null): bool
    {
        $builder = $this->model->builder();
        $builder->where('slug', $slug);

        if ($ignoreId !== null) {
            $builder->where('id !=', $ignoreId);
        }

        return $builder->limit(1)->countAllResults() > 0;
    }

    public function insert(LicenseTemplate $template): int
    {
        $id = $this->model->insert($template->toRow(), true);

        return (int) $id;
    }

    /**
     * PM2-LIC-03 (2026-12-28): the silent-posture guard — with
     * transException off (the production/child default) a failed UPDATE
     * (e.g. the racing name/slug UNIQUE collision) returns FALSE instead
     * of throwing, so the guard converts it into the loud failure the
     * command's translation arms catch (the insertWithSnapshot discipline:
     * never a silent success). The thrown shape passes through unchanged.
     */
    public function update(LicenseTemplate $template): void
    {
        $id = $template->id ?? throw new \InvalidArgumentException('Cannot update a template without an id.');

        if (! $this->model->update($id, $template->toRow())) {
            throw new \RuntimeException('license_templates update failed; the typed surface, not the raw guard.');
        }
    }

    /**
     * @param array<string, mixed> $where
     */
    private function countRows(array $where): int
    {
        $builder = $this->model->builder();

        foreach ($where as $column => $value) {
            $builder->where($column, $value);
        }

        return $builder->countAllResults();
    }

    private function findOneBy(string $column, string $value): ?LicenseTemplate
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where($column, $value)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : LicenseTemplate::fromRow($row);
    }
}
