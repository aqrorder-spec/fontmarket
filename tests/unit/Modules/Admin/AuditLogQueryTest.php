<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Admin;

use Common\Pagination\PageRequest;
use DateTimeImmutable;
use Modules\Admin\Application\Queries\AuditLogQuery;
use Modules\Admin\Domain\Entities\AuditLogEntry;
use Tests\Support\Admin\FixedClock;
use Tests\Support\Admin\InMemoryAuditLogRepository;
use Tests\Support\TestCase;

/**
 * AuditLogQuery unit lane over the in-memory repository (ADM; WAV-01
 * authored-only): filter combinations (action / actorId / targetType /
 * since), newest-first ordering, bounded paging, and the 30-day
 * actionSummary window.
 *
 * @covers AUTH-005 ADM (audit viewer query filters + paging)
 */
final class AuditLogQueryTest extends TestCase
{
    private InMemoryAuditLogRepository $repository;

    private AuditLogQuery $query;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = new InMemoryAuditLogRepository();
        $this->query     = new AuditLogQuery($this->repository, new FixedClock());

        // FixedClock pins "now" at 2026-12-18 12:00 → summary window starts
        // 2026-11-18 12:00; the settings.updated row below predates it.
        $this->repository->insert(self::entry('user.login', 'user', 7, '2026-12-18 10:00:00'));
        $this->repository->insert(self::entry('user.login', 'user', 8, '2026-12-17 09:00:00'));
        $this->repository->insert(self::entry('settings.updated', 'settings', 7, '2026-11-01 08:00:00'));
    }

    private static function entry(string $action, string $targetType, ?int $actorId, string $occurredAt): AuditLogEntry
    {
        $at = new DateTimeImmutable($occurredAt);

        return new AuditLogEntry(null, $at, $actorId, $actorId === null ? [] : ['admin'], $action, $targetType, (string) $actorId, null, null, $at);
    }

    private static function page(int $page = 1, int $perPage = 10): PageRequest
    {
        return PageRequest::fromQuery(['page' => $page, 'perPage' => $perPage], [], 'newest');
    }

    public function testListIsNewestFirst(): void
    {
        $result = $this->query->list([], self::page());

        self::assertSame(3, $result->total);
        self::assertSame('user.login', $result->items[0]['action']);
        self::assertSame('2026-12-18 10:00:00', $result->items[0]['occurred_at']);
        self::assertSame('settings.updated', $result->items[2]['action']);
    }

    public function testListFiltersByAction(): void
    {
        $result = $this->query->list(['action' => 'user.login'], self::page());

        self::assertSame(2, $result->total);

        foreach ($result->items as $row) {
            self::assertSame('user.login', $row['action']);
        }
    }

    public function testListFiltersByActorId(): void
    {
        $result = $this->query->list(['actorId' => 7], self::page());

        self::assertSame(2, $result->total);
        self::assertSame('user.login', $result->items[0]['action']);
        self::assertSame('settings.updated', $result->items[1]['action']);
    }

    public function testListFiltersByTargetType(): void
    {
        $result = $this->query->list(['targetType' => 'settings'], self::page());

        self::assertSame(1, $result->total);
        self::assertSame('settings.updated', $result->items[0]['action']);
    }

    public function testListFiltersSince(): void
    {
        $result = $this->query->list(['since' => new DateTimeImmutable('2026-12-18 00:00:00')], self::page());

        self::assertSame(1, $result->total);
        self::assertSame('2026-12-18 10:00:00', $result->items[0]['occurred_at']);
    }

    public function testListCombinesFiltersWithAnd(): void
    {
        $result = $this->query->list(['action' => 'user.login', 'actorId' => 8], self::page());

        self::assertSame(1, $result->total);
        self::assertSame(8, $result->items[0]['actor_id']);
    }

    public function testListPagesBounded(): void
    {
        $first = $this->query->list([], self::page(1, 2));

        self::assertSame(3, $first->total);
        self::assertCount(2, $first->items);

        $second = $this->query->list([], self::page(2, 2));

        self::assertSame(3, $second->total);
        self::assertCount(1, $second->items);
        self::assertSame('settings.updated', $second->items[0]['action'], 'Page 2 holds the oldest entry.');
    }

    public function testActionSummaryCountsOnlyWithinTheRollingWindow(): void
    {
        $summary = $this->query->actionSummary();

        // settings.updated (2026-11-01) is older than the 30-day window and
        // must not be counted.
        self::assertSame([['action' => 'user.login', 'count' => 2]], $summary);
    }

    public function testActionSummaryOrdersLargestCountFirst(): void
    {
        $this->repository->insert(self::entry('settings.updated', 'settings', 7, '2026-12-17 11:00:00'));
        $this->repository->insert(self::entry('settings.updated', 'settings', 7, '2026-12-16 11:00:00'));

        $summary = $this->query->actionSummary();

        self::assertSame('settings.updated', $summary[0]['action']);
        self::assertSame(2, $summary[0]['count']);
        self::assertSame('user.login', $summary[1]['action']);
        self::assertSame(2, $summary[1]['count']);
    }
}
