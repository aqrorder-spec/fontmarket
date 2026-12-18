<?php

declare(strict_types=1);

namespace Tests\Support\Admin;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use DateTimeImmutable;
use Modules\Admin\Domain\Contracts\AuditLogRepositoryInterface;
use Modules\Admin\Domain\Entities\AuditLogEntry;

/**
 * In-memory audit_logs store for the unit lane (WAV-01: authored, never
 * executed against a database).
 *
 * Mirrors DatabaseAuditLogRepository semantics exactly:
 *   - insert appends (never mutates);
 *   - list filters (action / actorId / targetType / since) AND-combined,
 *     newest first, bounded by the PageRequest;
 *   - countByAction groups at/after $since, largest count first.
 *
 * @covers ADM (repository semantics in the unit lane)
 */
final class InMemoryAuditLogRepository implements AuditLogRepositoryInterface
{
    /** @var list<AuditLogEntry> insertion-ordered append-only store */
    public array $rows = [];

    public function insert(AuditLogEntry $entry): void
    {
        $this->rows[] = $entry;
    }

    /**
     * @param array{action?: ?string, actorId?: ?int, targetType?: ?string, since?: ?DateTimeImmutable} $filters
     */
    public function list(array $filters, PageRequest $page): PageResult
    {
        $matched = array_values(array_filter(
            $this->rows,
            static fn (AuditLogEntry $entry): bool => self::matches($entry, $filters),
        ));

        // Newest first; PHP 8 usort is stable so the insertion order breaks
        // ties exactly like `ORDER BY occurred_at DESC, id DESC`.
        usort($matched, static fn (AuditLogEntry $a, AuditLogEntry $b): int => $b->occurredAt <=> $a->occurredAt);

        $total = count($matched);
        $items = array_slice($matched, $page->offset(), $page->perPage);

        /** @var PageResult<AuditLogEntry> $result */
        $result = new PageResult($items, $page->page, $page->perPage, $total);

        return $result;
    }

    public function countByAction(DateTimeImmutable $since): array
    {
        $counts = [];

        foreach ($this->rows as $entry) {
            if ($entry->occurredAt >= $since) {
                $counts[$entry->action] = ($counts[$entry->action] ?? 0) + 1;
            }
        }

        arsort($counts, SORT_NUMERIC);
        ksort($counts, SORT_STRING);

        $summary = [];

        foreach ($counts as $action => $count) {
            $summary[] = ['action' => (string) $action, 'count' => (int) $count];
        }

        return $summary;
    }

    /**
     * @param array{action?: ?string, actorId?: ?int, targetType?: ?string, since?: ?DateTimeImmutable} $filters
     */
    private static function matches(AuditLogEntry $entry, array $filters): bool
    {
        $action     = $filters['action'] ?? null;
        $actorId    = $filters['actorId'] ?? null;
        $targetType = $filters['targetType'] ?? null;
        $since      = $filters['since'] ?? null;

        if (is_string($action) && $action !== '' && $entry->action !== $action) {
            return false;
        }

        if (is_int($actorId) && $actorId > 0 && $entry->actorId !== $actorId) {
            return false;
        }

        if (is_string($targetType) && $targetType !== '' && $entry->targetType !== $targetType) {
            return false;
        }

        if ($since instanceof DateTimeImmutable && $entry->occurredAt < $since) {
            return false;
        }

        return true;
    }
}
