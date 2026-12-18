<?php

declare(strict_types=1);

namespace Modules\Admin\Domain\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use DateTimeImmutable;
use Modules\Admin\Domain\Entities\AuditLogEntry;

/**
 * Persistence contract for the audit_logs append-only store (PRD invariant
 * 13; ADR-0012).
 *
 * RETENTION (AdminRules::RETENTION_NONE): there are deliberately NO
 * update()/delete()/prune() methods — rows are immutable once written.
 * Adding mutation here is a contract violation, not an extension.
 *
 * insert() runs through the SHARED database connection so the write joins
 * the caller's open transaction and rolls back with it (invariant 15
 * analogue; see DatabaseAuditWriter).
 *
 * @covers ADM (audit trail repository contract)
 */
interface AuditLogRepositoryInterface
{
    /**
     * Append one entry. Never mutates existing rows.
     */
    public function insert(AuditLogEntry $entry): void;

    /**
     * Newest-first page of entries matching the optional filters.
     *
     * Filters are AND-combined; absent/empty filters match all rows.
     *
     * @param array{action?: ?string, actorId?: ?int, targetType?: ?string, since?: ?DateTimeImmutable} $filters
     *
     * @return PageResult<AuditLogEntry>
     */
    public function list(array $filters, PageRequest $page): PageResult;

    /**
     * Per-action totals at/after $since (dashboard audit summary tile).
     *
     * @return list<array{action: string, count: int}> rows, largest count first
     */
    public function countByAction(DateTimeImmutable $since): array;
}
