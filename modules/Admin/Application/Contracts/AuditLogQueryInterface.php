<?php

declare(strict_types=1);

namespace Modules\Admin\Application\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use DateTimeImmutable;

/**
 * Audit trail read seam for the admin audit viewer and dashboard summary
 * (PRD §6.14 ADM; ADR-0012).
 *
 * Any-scope by design: the CALLER gates ADMIN_AUDIT_READ — Presentation
 * performs the permission check, never this query (Analytics precedent).
 *
 * @covers ADM (audit viewer query)
 */
interface AuditLogQueryInterface
{
    /**
     * Newest-first page of audit entries matching the optional filters.
     *
     * Filters are AND-combined; absent/empty filters match all rows.
     *
     * @param array{action?: ?string, actorId?: ?int, targetType?: ?string, since?: ?DateTimeImmutable} $filters
     *
     * @return PageResult<array<string, mixed>> rows are AuditLogEntry::toArray() payloads
     */
    public function list(array $filters, PageRequest $page): PageResult;

    /**
     * Per-action totals over the rolling window defined by
     * AdminRules::ACTION_SUMMARY_WINDOW_DAYS (dashboard audit tile).
     *
     * @return list<array{action: string, count: int}> largest count first
     */
    public function actionSummary(): array;
}
