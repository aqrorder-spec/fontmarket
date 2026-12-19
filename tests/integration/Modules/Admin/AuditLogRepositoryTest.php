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
 * audit_logs repository integration lane (ADM; PRD invariant 13; WAV-01
 * authored-only — never executed in this sandbox).
 *
 * Runs against the SQLite in-memory `tests` group (Config\Database::$tests)
 * with the Admin module migration
 * 2026-12-18-150000_CreateAuditLogs.php (namespace-scoped migration runner —
 * no Shield/users tables are needed: audit_logs has no foreign keys by
 * design, the trail survives the referenced rows).
 *
 * @covers ADM (audit repository insert + list + summary)
 */
final class AuditLogRepositoryTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * SQLite tests group (see tests/_support/TestCase.php).
     */
    protected $DBGroup = 'tests';

    /**
     * The Admin namespace carries exactly ONE migration (CreateAuditLogs);
     * the table comes from the shared once-migration, and each test starts
     * from an empty audit_logs (the old $refresh=true wiped the WHOLE shared
     * schema on every setUp — see tests/_support/TestCase.php).
     */
    protected $migrate     = true;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = 'Modules\Admin';
    protected $seed        = '';

    protected function setUp(): void
    {
        parent::setUp();

        \Tests\Support\Table::clear('audit_logs');
    }

    private DatabaseAuditLogRepository $repository;

    public function testInsertPersistsAnAppendOnlyRow(): void
    {
        $this->repository()->insert(self::entry('settings.updated', 'settings', 7, ['admin', 'buyer'], '2026-12-18 11:00:00', '{"user_id":7}'));

        $this->seeInDatabase('audit_logs', [
            'action'      => 'settings.updated',
            'actor_id'    => 7,
            'target_type' => 'settings',
        ]);
        $this->seeInDatabase('audit_logs', [
            'actor_groups' => '["admin","buyer"]',
        ]);
        $this->seeInDatabase('audit_logs', [
            'context' => '{"user_id":7}',
        ]);
    }

    public function testListReturnsNewestFirstAndRoundTripsGroupsAndContext(): void
    {
        $this->repository()->insert(self::entry('user.login', 'user', 7, ['admin'], '2026-12-17 09:00:00', '{"attempts":1}'));
        $this->repository()->insert(self::entry('user.login', 'user', 8, ['buyer'], '2026-12-18 10:00:00', null));
        $this->repository()->insert(self::entry('settings.updated', 'settings', 8, ['admin'], '2026-12-16 08:00:00', '{"user_id":8}'));

        $result = $this->repository()->list([], self::page());

        self::assertSame(3, $result->total);
        self::assertSame('2026-12-18 10:00:00', $result->items[0]->occurredAt->format('Y-m-d H:i:s'), 'Newest first.');
        self::assertSame(['buyer'], $result->items[0]->actorGroups, 'Groups JSON round-trips.');
        self::assertNull($result->items[0]->contextJson, 'Null context round-trips as null.');
        self::assertSame('{"user_id":8}', $result->items[2]->contextJson);
    }

    public function testListFiltersByActionActorTargetAndSince(): void
    {
        $this->repository()->insert(self::entry('user.login', 'user', 7, ['admin'], '2026-12-17 09:00:00', null));
        $this->repository()->insert(self::entry('user.login', 'user', 8, ['buyer'], '2026-12-18 10:00:00', null));
        $this->repository()->insert(self::entry('settings.updated', 'settings', 8, ['admin'], '2026-12-16 08:00:00', null));

        $byAction = $this->repository()->list(['action' => 'user.login'], self::page());

        self::assertSame(2, $byAction->total);

        $byActor = $this->repository()->list(['actorId' => 8], self::page());

        self::assertSame(2, $byActor->total);

        $byTarget = $this->repository()->list(['targetType' => 'settings'], self::page());

        self::assertSame(1, $byTarget->total);

        $since = $this->repository()->list(['since' => new DateTimeImmutable('2026-12-17 12:00:00')], self::page());

        self::assertSame(1, $since->total);
        self::assertSame(8, $since->items[0]->actorId);
    }

    public function testListPagesBounded(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $this->repository()->insert(self::entry(
                'user.login',
                'user',
                $i,
                ['buyer'],
                sprintf('2026-12-1%d 09:00:00', $i),
                null,
            ));
        }

        $first = $this->repository()->list([], self::page(1, 2));

        self::assertSame(3, $first->total);
        self::assertCount(2, $first->items);

        $second = $this->repository()->list([], self::page(2, 2));

        self::assertSame(3, $second->total);
        self::assertCount(1, $second->items);
    }

    public function testCountByActionGroupsSinceWindowOnly(): void
    {
        $this->repository()->insert(self::entry('user.login', 'user', 7, ['admin'], '2026-12-17 09:00:00', null));
        $this->repository()->insert(self::entry('user.login', 'user', 8, ['buyer'], '2026-12-18 10:00:00', null));
        // Outside the window below (2026-11-18 00:00:00).
        $this->repository()->insert(self::entry('settings.updated', 'settings', 8, ['admin'], '2026-11-01 08:00:00', null));

        $summary = $this->repository()->countByAction(new DateTimeImmutable('2026-11-18 00:00:00'));

        self::assertSame([['action' => 'user.login', 'count' => 2]], $summary);
    }

    public function testInsertNeverMutatesExistingRows(): void
    {
        $this->repository()->insert(self::entry('user.login', 'user', 7, ['admin'], '2026-12-17 09:00:00', '{"n":1}'));

        $this->repository()->insert(self::entry('user.login', 'user', 8, ['buyer'], '2026-12-18 10:00:00', '{"n":2}'));

        // Append-only invariant: the first row is untouched after a second
        // append (no update/delete statements exist on the repository).
        $this->seeInDatabase('audit_logs', [
            'actor_id' => 7,
            'context'  => '{"n":1}',
        ]);

        $result = $this->repository()->list(['actorId' => 7], self::page());

        self::assertSame(1, $result->total);
        self::assertSame('{"n":1}', $result->items[0]->contextJson);
    }

    // ----------------------------------------------------------------
    // Helpers
    // ----------------------------------------------------------------

    private function repository(): DatabaseAuditLogRepository
    {
        return $this->repository ??= new DatabaseAuditLogRepository(
            \Config\Database::connect('tests'),
        );
    }

    private static function page(int $page = 1, int $perPage = 10): PageRequest
    {
        return PageRequest::fromQuery(['page' => $page, 'perPage' => $perPage], [], 'newest');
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

        return new AuditLogEntry(null, $at, $actorId, $groups, $action, $targetType, $actorId === null ? null : (string) $actorId, $contextJson, 'req_test', $at);
    }
}
