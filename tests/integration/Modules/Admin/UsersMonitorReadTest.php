<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Admin;

use Common\Pagination\PageRequest;
use Modules\Admin\Application\Queries\UsersMonitorQuery;
use Modules\Admin\Infrastructure\Repositories\DatabaseUsersMonitorRead;
use Tests\Support\TestCase;

/**
 * ERN-5 users-monitor gate (external audit P1-2 class closure): the
 * Application query orchestrates ONLY — SQL lives in the Infrastructure
 * read repository (DatabaseUsersMonitorRead) behind the Domain contract
 * (UsersMonitorReadInterface); the explicit id/email/active/created_at
 * projection and newest-first ordering survive the move.
 *
 * Shared-lane discipline: Shield's users table is NEVER truncated across
 * the suite (Tests\Support\Table), so fixture rows are idempotent and the
 * assertions are relative (delta counts, ordering, projection shape) —
 * never absolute row counts.
 *
 * @covers ADM (users monitor read)
 */
final class UsersMonitorReadTest extends TestCase
{
    /** Fixture ids (idempotent inserts; rows persist across the suite run). */
    private const USER_IDS = [701, 702, 703];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::USER_IDS as $index => $id) {
            $existing = db()->table('users')->select('id')->where('id', $id)->limit(1)->get()->getRowArray();

            if ($existing !== null) {
                continue;
            }

            db()->table('users')->insert([
                'id'         => $id,
                'email'      => sprintf('monitor-%d@example.test', $id),
                'active'     => $id === 703 ? 0 : 1,
                'created_at' => sprintf('2026-12-%02d 10:00:00', $index + 1),
            ]);
        }
    }

    public function testReadProjectsExplicitColumnsNewestFirst(): void
    {
        $read = new DatabaseUsersMonitorRead();

        $rows = $read->listRows(PageRequest::of(1, 1000, 'newest'));

        // Relative ordering: the three fixture ids appear newest-first
        // (higher id first) in the global newest-first listing.
        $positions = [];

        foreach ($rows as $index => $row) {
            if (in_array((int) $row['id'], self::USER_IDS, true)) {
                $positions[(int) $row['id']] = $index;
            }
        }

        self::assertCount(3, $positions, 'All three fixture users must be visible to the monitor read.');
        self::assertLessThan($positions[702], $positions[703], 'Newest-first: 703 (higher id) sorts before 702.');
        self::assertLessThan($positions[701], $positions[702], 'Newest-first: 702 sorts before 701.');

        // Explicit projection only — never SELECT *.
        $fixtureRow = $rows[$positions[701]];

        self::assertSame(['id', 'email', 'active', 'created_at'], array_keys($fixtureRow));
        self::assertSame('monitor-701@example.test', (string) $fixtureRow['email']);
    }

    public function testQueryOrchestratesWithoutApplicationSql(): void
    {
        $read  = new DatabaseUsersMonitorRead();
        $query = new UsersMonitorQuery($read);

        $page = $query->list(PageRequest::of(1, 1000, 'newest'));

        // Consistency: the orchestrated total equals the raw read's row
        // count (whatever other lanes left in the shared users table).
        self::assertSame(count($read->listRows(PageRequest::of(1, 1000, 'newest'))), $query->count());
        self::assertSame($page->total, $query->count());
        self::assertGreaterThanOrEqual(3, $page->total);

        $mine = array_values(array_filter(
            $page->items,
            static fn ($row): bool => in_array($row->id, self::USER_IDS, true),
        ));

        self::assertCount(3, $mine);

        $newest = $mine[0];

        self::assertSame(703, $newest->id);
        self::assertSame('monitor-703@example.test', $newest->email);
        self::assertSame(0, $newest->active, 'The inactive flag travels through the projection.');
        self::assertSame('2026-12-03 10:00:00', $newest->createdAt);
    }
}
