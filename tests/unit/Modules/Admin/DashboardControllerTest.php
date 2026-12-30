<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Admin;

use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use DateTimeImmutable;
use Modules\Admin\Application\Queries\AuditLogQuery;
use Modules\Admin\Domain\Entities\AuditLogEntry;
use Modules\Admin\Presentation\Admin\DashboardController;
use Tests\Support\Admin\FakeAnalyticsDashboard;
use Tests\Support\Admin\FakeFinanceOverview;
use Tests\Support\Admin\FakeModerationQueue;
use Tests\Support\Admin\FakeOrderQuery;
use Tests\Support\Admin\FakePaymentAdminQuery;
use Tests\Support\Admin\FakeUsersMonitorQuery;
use Tests\Support\Admin\FixedClock;
use Tests\Support\Admin\InMemoryAuditLogRepository;
use Tests\Support\TestCase;

/**
 * DashboardController tile assembly unit lane (PRD §6.14 ADM; WAV-01
 * authored-only).
 *
 * assembleTiles() is the pure seam: cross-module collaborators (fakes in
 * tests/_support/Admin) + an Authorizer go in, ViewModel tile arrays come
 * out. Asserts the per-tile permission model — every tile appears ONLY
 * when its permission is held.
 *
 * @covers ADM (dashboard per-tile permission gating)
 */
final class DashboardControllerTest extends TestCase
{
    private FixedClock $clock;

    private InMemoryAuditLogRepository $auditStore;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clock = new FixedClock();

        // Two 'user.login' entries inside the 30-day window → audit tile count.
        $this->auditStore = new InMemoryAuditLogRepository();
        $this->auditStore->insert(new AuditLogEntry(
            null,
            new DateTimeImmutable('2026-12-17 09:00:00'),
            7,
            ['admin'],
            'user.login',
            'user',
            '7',
            null,
            'req_test',
            new DateTimeImmutable('2026-12-17 09:00:00'),
        ));
        $this->auditStore->insert(new AuditLogEntry(
            null,
            new DateTimeImmutable('2026-12-18 10:00:00'),
            8,
            ['buyer'],
            'user.login',
            'user',
            '8',
            null,
            'req_test',
            new DateTimeImmutable('2026-12-18 10:00:00'),
        ));
    }

    /**
     * @param list<string> $permissions
     */
    private function tiles(array $permissions): array
    {
        $actor = $this->actorContext(1, ['admin'], $permissions);

        return DashboardController::assembleTiles(
            Authorizer::forActor($actor),
            $this->clock->now(),
            new FakeFinanceOverview(),
            new FakeAnalyticsDashboard(),
            new FakeOrderQuery(),
            new FakePaymentAdminQuery(),
            new FakeModerationQueue(),
            new AuditLogQuery($this->auditStore, $this->clock),
            new FakeUsersMonitorQuery(),
        );
    }

    public function testFullCapabilityActorSeesEveryTile(): void
    {
        $tiles = $this->tiles([
            Permissions::FINANCE_LEDGER_READ,
            Permissions::ANALYTICS_READ,
            Permissions::ORDERS_ANY_READ,
            Permissions::ADMIN_USERS_MANAGE,
            Permissions::ADMIN_AUDIT_READ,
        ]);

        self::assertSame(
            ['finance', 'analytics', 'orders', 'payments', 'users', 'moderation', 'audit'],
            array_keys($tiles),
            'Tile presence and ordering follow the capability checks (the users tile added by PM-RIDER-01 §5.7).',
        );
    }

    /**
     * PM-RIDER-01 (PM-AUD-05 §5.7): the empty-dashboard gap — a holder of
     * ONLY admin.users.manage previously passed the umbrella gate (the
     * permission is listed in TILE_PERMISSIONS) yet saw ZERO tiles. The
     * users tile assembles for exactly that holder now.
     */
    public function testUsersManageOnlyActorSeesExactlyTheUsersTile(): void
    {
        $tiles = $this->tiles([Permissions::ADMIN_USERS_MANAGE]);

        self::assertSame(['users'], array_keys($tiles), 'A users.manage-only holder gets the users monitor tile, never an empty dashboard.');
        self::assertSame(7, $tiles['users']['total']);
        self::assertSame(5, $tiles['users']['recent'], 'The recent count is the small page (perPage 5) slice.');
    }

    public function testBuyerSeesNoTiles(): void
    {
        self::assertSame([], $this->tiles([]), 'A buyer gets an empty tile map (umbrella gate denies upstream).');
    }

    public function testAnalyticsOnlyActorSeesExactlyTheAnalyticsTile(): void
    {
        $tiles = $this->tiles([Permissions::ANALYTICS_READ]);

        self::assertSame(['analytics'], array_keys($tiles));
    }

    public function testOrderPermissionUnlocksBothOrdersAndPaymentsTiles(): void
    {
        $tiles = $this->tiles([Permissions::ORDERS_ANY_READ]);

        self::assertSame(['orders', 'payments'], array_keys($tiles));
        self::assertSame(57, $tiles['orders']['total']);
        self::assertSame(9, $tiles['payments']['total']);
    }

    public function testFinanceTileCarriesTheCannedTotals(): void
    {
        $tiles = $this->tiles([Permissions::FINANCE_LEDGER_READ]);

        self::assertSame('2026-11-18', $tiles['finance']['window_start'], '30-day window start.');
        self::assertSame(125_000, $tiles['finance']['totals'][0]['gross_minor']);
        self::assertSame('USD', $tiles['finance']['totals'][0]['currency']);
    }

    public function testAnalyticsTileCarriesTheCannedEventCounts(): void
    {
        $tiles = $this->tiles([Permissions::ANALYTICS_READ]);

        self::assertSame(120, $tiles['analytics']['counts']['page.view']);
        self::assertSame(45, $tiles['analytics']['counts']['product.preview']);
    }

    public function testAuditReadUnlocksModerationAndAuditTilesWithSummaryCounts(): void
    {
        $tiles = $this->tiles([Permissions::ADMIN_AUDIT_READ]);

        self::assertSame(3, $tiles['moderation']['total']);
        self::assertSame([['action' => 'user.login', 'count' => 2]], $tiles['audit']['summary']);
    }
}
