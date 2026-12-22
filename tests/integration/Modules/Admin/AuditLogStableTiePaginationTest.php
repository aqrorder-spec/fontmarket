<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Admin;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Pagination\PageRequest;
use DateTimeImmutable;
use Modules\Admin\Domain\Entities\AuditLogEntry;
use Modules\Admin\Infrastructure\Repositories\DatabaseAuditLogRepository;
use Tests\Support\TestCase;

/**
 * Stable-ordering pagination lane (E2E-ESC "Pagination — stable ordering"
 * P1; FLOW-TEST-MATRIX row "Pagination/Stable ordering"): when rows share
 * an IDENTICAL created_at/occurred_at timestamp, the composite
 * (occurred_at DESC, id DESC) tie-breaker must keep pagination
 * deterministic — no row appears twice, none is skipped, every page is
 * strictly ordered, across every page window.
 *
 * The audit-log listing is the canonical append-only list (the same
 * composite-tie pattern the repository survey found on every module list
 * — session-13 survey, docs/audit/README.md W2 disposition).
 *
 * @covers PRD-27.2
 */
final class AuditLogStableTiePaginationTest extends TestCase
{
    use DatabaseTestTrait;

    protected $DBGroup    = 'tests';
    protected $migrate     = true;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = 'Modules\Admin';
    protected $seed        = '';

    private const TIE_TIMESTAMP = '2026-12-22 10:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        \Tests\Support\Table::clear('audit_logs');
    }

    public function testIdenticalTimestampsPaginateWithoutDuplicatesOrLoss(): void
    {
        $repository = new DatabaseAuditLogRepository(
            \Config\Database::connect('tests'),
        );

        // 8 rows, ALL sharing the exact same occurred_at (the worst case
        // for a sort without a unique tie-breaker).
        foreach (range(1, 8) as $i) {
            $repository->insert(self::entry(
                'tie.probe',
                'marketplace_setting',
                7,
                ['admin'],
                self::TIE_TIMESTAMP,
                '{"i":' . $i . '}',
            ));
        }

        $perPage = 3;

        $seenIds   = [];
        $lastFirst = [];

        // Page windows: 3 + 3 + 2, then an out-of-range page 4 (empty,
        // consistent metadata — E2E-ESC "Boundaries" companion behavior).
        foreach ([1, 2, 3, 4] as $pageNo) {
            $result = $repository->list(
                [],
                PageRequest::fromQuery(
                    ['page' => $pageNo, 'perPage' => $perPage],
                    [],
                    'newest',
                ),
            );

            $this->assertSame(8, $result->total, 'total must count every tied row once');
            $this->assertSame($pageNo, $result->page);
            $this->assertSame($perPage, $result->perPage);

            $ids = array_map(
                static fn (AuditLogEntry $entry): int => (int) $entry->id,
                $result->items,
            );

            // Strictly descending id order WITHIN the page.
            $descending = $ids;
            rsort($descending, SORT_NUMERIC);

            $this->assertSame($descending, $ids, "page {$pageNo} is not in tie-break order");

            // Cross-page: pages must be disjoint and their union complete.
            $this->assertSame(
                [],
                array_intersect($seenIds, $ids),
                "page {$pageNo} repeats a row already served (duplicate across pages)",
            );

            $lastFirst[] = $ids[0] ?? null;
            $seenIds     = array_merge($seenIds, $ids);
        }

        // 8 distinct rows total, the 4th page is empty.
        $this->assertCount(8, array_unique($seenIds), 'every tied row must be served exactly once');
        $this->assertNull($lastFirst[3], 'out-of-range page must be empty');
    }

    /**
     * @param list<string> $groups
     */
    private static function entry(
        string $action,
        string $targetType,
        ?int $actorId,
        array $groups,
        string $occurredAt,
        ?string $contextJson,
    ): AuditLogEntry {
        $at = new DateTimeImmutable($occurredAt);

        return new AuditLogEntry(null, $at, $actorId, $groups, $action, $targetType, $actorId === null ? null : (string) $actorId, $contextJson, 'req_tie', $at);
    }
}
