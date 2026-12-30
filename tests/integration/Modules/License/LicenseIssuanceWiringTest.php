<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\License;

use Common\Events\EventDispatcher;
use Modules\Admin\Database\Migrations\CreateAuditLogs;
use Modules\License\Config\Services as LicenseServices;
use Modules\License\Database\Migrations\CreateLicenseSnapshotsEntitlements;
use Modules\Notification\Application\OutboxProcessor;
use Modules\Notification\Database\Migrations\CreateNotificationTables;
use Modules\Notification\Infrastructure\Repositories\OutboxEventRepository;
use Modules\Order\Domain\Events\OrderPaid;
use ReflectionProperty;
use Tests\Support\Notification\FixedClock;
use Tests\Support\Order\OrderTestDatabase;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * WO Phase 3 (2026-12-30, §6.2 "Production wiring proof is mandatory"): the
 * entitlement issuance's PRODUCTION wiring — `License\Config\Services::register()`'s
 * `service('eventDispatcher')->subscribe('order.paid', …)` — was the one
 * critical subscription with NO lane through the real registry. The mutation
 * probe proved it: with the subscription REMOVED the full Tests suite stayed
 * green (every issuance test called `issueEntitlements()->issue()` directly;
 * the only path a buyer's paid order takes to an entitlement was untested as
 * wiring — the PM6-FIN-01 class, on the LICENSE side of order.paid).
 *
 * This lane drives the whole path on the real schema: the production wiring
 * on a dispatcher of this lane's own, one real 'order.paid' outbox row through
 * the REAL OutboxProcessor → exactly ONE entitlement per order item, the
 * `license.entitlement_issued` audit rows, and the order moved to fulfilled.
 * With the wiring removed this lane is RED — that is its acceptance.
 *
 * @covers LIC-001
 */
final class LicenseIssuanceWiringTest extends TestCase
{
    private const BUYER_ID  = 971;
    private const CREATOR_A = 972;

    private static bool $modulesRegistered = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (! self::$modulesRegistered) {
            \Config\Services::registerModules();
            self::$modulesRegistered = true;
        }

        if (! Table::exists('license_snapshots')) {
            (new CreateLicenseSnapshotsEntitlements())->up();
        }

        if (! Table::exists('audit_logs')) {
            (new CreateAuditLogs())->up();
        }

        if (! Table::exists('notification_attempts')) {
            (new CreateNotificationTables())->up();
        }

        OrderTestDatabase::stageAll([self::BUYER_ID, self::CREATOR_A]);
    }

    protected function tearDown(): void
    {
        Table::clear('entitlements');
        Table::clear('license_snapshots');
        Table::clear('outbox_events');
        Table::clear('notification_attempts');
        Table::truncateMaster();

        parent::tearDown();
    }

    public function testTheRegisteredIssuanceWiringTurnsOneOrderPaidOutboxRowIntoOneEntitlementPerItem(): void
    {
        $orderId = $this->stagePaidOrder('FM-WO3LIC0000000001', 2);

        // The dispatcher AND the module's static registry are this lane's
        // own (the SettlementWiringTest recipe): register() is idempotent per
        // process, so a registry an earlier test already filled would turn
        // the real wiring into a no-op here — cold-start it. Both restored
        // in finally: the shared dispatcher keeps serving every later test.
        $original  = service('eventDispatcher');
        $lane      = new EventDispatcher();
        $factories = new ReflectionProperty(LicenseServices::class, 'factories');
        $shared    = new ReflectionProperty(LicenseServices::class, 'shared');

        $factoriesBefore = $factories->getValue();
        $sharedBefore    = $shared->getValue();

        \Config\Services::injectMock('eventDispatcher', $lane);

        try {
            $factories->setValue(null, []);
            $shared->setValue(null, []);

            LicenseServices::register();

            self::assertSame($lane, service('eventDispatcher'), 'The wiring subscribed on THIS lane dispatcher.');

            $clock  = new FixedClock();
            $events = new OutboxEventRepository(db(), $clock);

            $events->insert(new \Modules\Notification\Domain\Entities\OutboxEvent(
                null,
                'OE-WO3-LICENSE-1',
                'order.paid',
                (string) $orderId,
                $clock->nowString(),
                'Order',
                1,
                (new OrderPaid(
                    $orderId,
                    self::BUYER_ID,
                    'USD',
                    2000,
                    'PAY-WO3-WIRING',
                    new \DateTimeImmutable('2026-12-30 09:00:00'),
                ))->payload(),
            ));

            self::assertSame(1, (new OutboxProcessor($events, $lane, $clock))->process(10), 'The order.paid row dispatched and was marked processed.');

            $entitlements = db()->table('entitlements')->where('order_id', $orderId)->countAllResults();
            self::assertSame(2, (int) $entitlements, 'WO Phase 3: exactly ONE entitlement per order item through the PRODUCTION wiring.');

            $audit = db()->table('audit_logs')->where('action', 'license.entitlement_issued')->where('target_type', 'entitlement')->countAllResults();
            self::assertSame(2, (int) $audit, 'One license.entitlement_issued audit row per entitlement through the real audit writer.');

            $status = db()->table('orders')->where('id', $orderId)->get()->getRowArray()['status'] ?? null;
            self::assertSame('fulfilled', $status, 'The order moved paid -> fulfilled through the real status seam.');
        } finally {
            $factories->setValue(null, $factoriesBefore);
            $shared->setValue(null, $sharedBefore);
            \Config\Services::injectMock('eventDispatcher', $original);
        }
    }

    // ----------------------------------------------------------------
    // Fixture helpers (the SettlementWiringTest staging pattern)
    // ----------------------------------------------------------------

    private function stagePaidOrder(string $orderNumber, int $itemCount): int
    {
        $family  = OrderTestDatabase::family('WO3 License Wiring Family ' . $orderNumber);
        $product = OrderTestDatabase::product(self::CREATOR_A, $family, 'wo3-lic-wire-' . $orderNumber);
        $license = OrderTestDatabase::licenseOption($product, 1);

        $orderId = OrderTestDatabase::order(self::BUYER_ID, $orderNumber, [
            'status'         => 'paid',
            'currency'       => 'USD',
            'subtotal_minor' => 1000 * $itemCount,
            'discount_minor' => 0,
            'fee_minor'      => 0,
            'tax_minor'      => 0,
            'total_minor'    => 1000 * $itemCount,
            'paid_at'        => '2026-12-30 09:00:00',
        ]);

        for ($i = 0; $i < $itemCount; $i++) {
            OrderTestDatabase::item($orderId, $product, self::CREATOR_A, $license, [
                'unit_price_minor' => 1000,
                'total_minor'      => 1000,
            ]);
        }

        return $orderId;
    }
}
