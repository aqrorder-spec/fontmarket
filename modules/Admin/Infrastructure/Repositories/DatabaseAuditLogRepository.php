<?php

declare(strict_types=1);

namespace Modules\Admin\Infrastructure\Repositories;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use CodeIgniter\Database\BaseBuilder;
use CodeIgniter\Database\BaseConnection;
use DateTimeImmutable;
use Modules\Admin\Domain\Contracts\AuditLogRepositoryInterface;
use Modules\Admin\Domain\Entities\AuditLogEntry;

/**
 * audit_logs persistence (append-only; PRD invariant 13; ADR-0012).
 *
 * insert() goes through the SHARED database connection (CI4's db() is a
 * singleton — the caller injects the shared handle), so the insert joins
 * the caller's open transaction and rolls back with it. No try/catch on
 * purpose (DatabaseOutbox precedent): a swallowed failure would fork the
 * audit trail from the business write it guards.
 *
 * Reads are explicit projections — no SELECT * (the column list below is
 * the single mapping seam for AuditLogEntry::fromRow()).
 *
 * There are intentionally NO update/delete methods.
 *
 * @covers ADM (audit trail repository)
 */
final class DatabaseAuditLogRepository implements AuditLogRepositoryInterface
{
    /** Explicit projection: every audit_logs column (never SELECT *). */
    private const COLUMNS = 'id, occurred_at, actor_id, actor_groups, action, target_type, target_id, context, correlation_id, created_at';

    public function __construct(private readonly BaseConnection $db)
    {
    }

    public function insert(AuditLogEntry $entry): void
    {
        $now = $entry->occurredAt->format('Y-m-d H:i:s');

        $this->db->table('audit_logs')->insert([
            'occurred_at'    => $now,
            'actor_id'      => $entry->actorId,
            'actor_groups'  => $entry->actorGroups === []
                ? null
                : (string) json_encode($entry->actorGroups, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'action'        => $entry->action,
            'target_type'   => $entry->targetType,
            'target_id'     => $entry->targetId,
            'context'       => $entry->contextJson,
            'correlation_id' => $entry->correlationId,
            'created_at'    => $entry->createdAt->format('Y-m-d H:i:s'),
        ]);
        // Append-only: no update path, ever (invariant 13).
    }

    /**
     * @param array{action?: ?string, actorId?: ?int, targetType?: ?string, since?: ?DateTimeImmutable} $filters
     */
    public function list(array $filters, PageRequest $page): PageResult
    {
        // Count and rows use two fresh builders over the same connection —
        // deterministic, no shared query-builder state (PERF-DATA-01 safe).
        $countBuilder = $this->db->table('audit_logs');
        self::applyFilters($countBuilder, $filters);

        $total = (int) $countBuilder->countAllResults();

        $builder = $this->db->table('audit_logs')->select(self::COLUMNS);
        self::applyFilters($builder, $filters);

        $rows = $builder
            ->orderBy('occurred_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->limit($page->perPage, $page->offset())
            ->get()
            ->getResultArray();

        $entries = array_map(
            static fn (array $row): AuditLogEntry => AuditLogEntry::fromRow($row),
            $rows,
        );

        /** @var PageResult<AuditLogEntry> $result */
        $result = new PageResult($entries, $page->page, $page->perPage, $total);

        return $result;
    }

    public function countByAction(DateTimeImmutable $since): array
    {
        $rows = $this->db->table('audit_logs')
            ->select('action')
            ->selectCount('*', 'count')
            ->where('occurred_at >=', $since->format('Y-m-d H:i:s'))
            ->groupBy('action')
            ->orderBy('count', 'DESC')
            ->orderBy('action', 'ASC')
            ->get()
            ->getResultArray();

        $summary = [];

        foreach ($rows as $row) {
            $summary[] = [
                'action' => (string) ($row['action'] ?? ''),
                'count'  => (int) ($row['count'] ?? 0),
            ];
        }

        return $summary;
    }

    /**
     * AND-combine the optional filters onto the builder (no-op entries are
     * skipped).
     *
     * @param array{action?: ?string, actorId?: ?int, targetType?: ?string, since?: ?DateTimeImmutable} $filters
     */
    private static function applyFilters(BaseBuilder $builder, array $filters): void
    {
        $action     = $filters['action'] ?? null;
        $actorId    = $filters['actorId'] ?? null;
        $targetType = $filters['targetType'] ?? null;
        $since      = $filters['since'] ?? null;

        if (is_string($action) && $action !== '') {
            $builder->where('action', $action);
        }

        if (is_int($actorId) && $actorId > 0) {
            $builder->where('actor_id', $actorId);
        }

        if (is_string($targetType) && $targetType !== '') {
            $builder->where('target_type', $targetType);
        }

        if ($since instanceof DateTimeImmutable) {
            $builder->where('occurred_at >=', $since->format('Y-m-d H:i:s'));
        }
    }
}
