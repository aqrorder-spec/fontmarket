<?php

declare(strict_types=1);

namespace Modules\Admin\Application\Queries;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Common\Time\Clock;
use DateInterval;
use Modules\Admin\Application\Contracts\AuditLogQueryInterface;
use Modules\Admin\Config\AdminRules;
use Modules\Admin\Domain\Contracts\AuditLogRepositoryInterface;
use Modules\Admin\Domain\Entities\AuditLogEntry;

/**
 * Audit trail read model for the audit viewer + dashboard summary tile
 * (PRD §6.14 ADM; any-scope — the Presentation layer gates
 * ADMIN_AUDIT_READ, never this query).
 *
 * Thin by design: filtering/paging live in the repository (the module
 * owns both ends); this seam exists so cross-module consumers depend on
 * an Application contract, not the domain repository (CQRS discipline).
 *
 * @covers ADM (audit viewer query)
 */
final class AuditLogQuery implements AuditLogQueryInterface
{
    public function __construct(
        private readonly AuditLogRepositoryInterface $repository,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param array{action?: ?string, actorId?: ?int, targetType?: ?string, since?: ?DateTimeImmutable} $filters
     */
    public function list(array $filters, PageRequest $page): PageResult
    {
        $result = $this->repository->list($filters, $page);

        /** @var PageResult<array<string, mixed>> $rows */
        $rows = new PageResult(
            array_map(
                static fn (AuditLogEntry $entry): array => $entry->toArray(),
                $result->items,
            ),
            $result->page,
            $result->perPage,
            $result->total,
        );

        return $rows;
    }

    /**
     * @return list<array{action: string, count: int}>
     */
    public function actionSummary(): array
    {
        $since = $this->clock->now()->sub(
            new DateInterval(sprintf('P%dD', AdminRules::ACTION_SUMMARY_WINDOW_DAYS)),
        );

        return $this->repository->countByAction($since);
    }
}
