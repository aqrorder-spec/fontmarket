<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Finance;

use Common\Events\EventDispatcher;
use Modules\Admin\Database\Migrations\CreateAuditLogs;
use Modules\Finance\Config\Services as FinanceServices;
use Modules\Finance\Infrastructure\DatabaseProvider;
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
 * PM6-REM-01 (PM-AUD-06 finding PM6-FIN-01, 2026-12-30): the finance
 * projections' PRODUCTION wiring — `Finance\Config\Services::register()`'s
 * `service('eventDispatcher')->subscribe('order.paid', SettlementSubscriber)`
 * — had NO lane. The audit's mutation probe proved it: with BOTH finance
 * subscriptions removed the entire Tests suite stayed byte-identically
 * green (the third untested-wiring instance after Analytics PM4-COV-01
 * and email PM5-NOT-05 — this time on the LEDGER's only production entry
 * path).
 *
 * This lane drives the whole path on the real schema: the production
 * wiring (the register() the app/Config/Events.php pre_system hook
 * reaches through registerModules) on a dispatcher of this lane's own,
 * one real 'order.paid' outbox row through the REAL OutboxProcessor →
 * exactly ONE settlement ledger transaction (kind order_settlement) with
 * its entries and its audit row. With the wiring removed this lane is
 * RED — that is its acceptance (the mutation probe re-run at GREEN).
 *
 * @covers PM6-FIN-01 FIN-001 FIN-002
 */
final class SettlementWiringTest extends TestCase
{
    private const BUYER_ID  = 961;
    private const CREATOR_A = 962;
    private const CREATOR_B = 963;

    private static bool $modulesRegistered = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (! self::$modulesRegistered) {
            \Config\Services::registerModules();
            self::$modulesRegistered = true;
        }

        DatabaseProvider::migrate();

        if (! Table::exists('audit_logs')) {
            (new CreateAuditLogs())->up();
        }

        if (! Table::exists('notification_attempts')) {
            (new CreateNotificationTables())->up();
        }

        OrderTestDatabase::stageAll([self::BUYER_ID, self::CREATOR_A, self::CREATOR_B]);
    }

    protected function tearDown(): void
    {
        Table::clear('outbox_events');
        Table::clear('notification_attempts');
        Table::truncateMaster();

        parent::tearDown();
    }

    public function testTheRegisteredSettlementWiringTurnsOneOrderPaidOutboxRowIntoOneLedgerSettlement(): void
    {
        $orderId = $this->stagePaidOrder('FM-PM6WIRE0000000001', [
            [self::CREATOR_A, 3000],
            [self::CREATOR_B, 2000],
        ]);

        // The dispatcher AND the module's static registry are this lane's
        // own (the AnalyticsWildcardWiringTest recipe): register() is
        // idempotent per process, so a registry an earlier test already
        // filled would turn the real wiring into a no-op here — cold-start
        // it. Both restored in finally: the shared dispatcher keeps
        // serving every later test.
        $original  = service('eventDispatcher');
        $lane      = new EventDispatcher();
        $factories = new ReflectionProperty(FinanceServices::class, 'factories');
        $shared    = new ReflectionProperty(FinanceServices::class, 'shared');

        $factoriesBefore = $factories->getValue();
        $sharedBefore    = $shared->getValue();

        \Config\Services::injectMock('eventDispatcher', $lane);

        try {
            $factories->setValue(null, []);
            $shared->setValue(null, []);

            FinanceServices::register();

            self::assertSame($lane, service('eventDispatcher'), 'The wiring subscribed on THIS lane dispatcher.');

            $clock  = new FixedClock();
            $events = new OutboxEventRepository(db(), $clock);

            $events->insert(new \Modules\Notification\Domain\Entities\OutboxEvent(
                null,
                'OE-PM6-SETTLE-1',
                'order.paid',
                (string) $orderId,
                $clock->nowString(),
                'Order',
                1,
                (new OrderPaid(
                    $orderId,
                    self::BUYER_ID,
                    'USD',
                    5000,
                    'PAY-PM6-WIRING',
                    new \DateTimeImmutable('2026-12-30 09:00:00'),
                ))->payload(),
            ));

            self::assertSame(1, (new OutboxProcessor($events, $lane, $clock))->process(10), 'The order.paid row dispatched to the REGISTERED settlement subscriber.');

            $txn = db()->table('ledger_transactions')->where('order_id', $orderId)->get()->getResultArray();

            self::assertCount(1, $txn, 'PM6-FIN-01: exactly ONE settlement transaction through the production wiring.');
            self::assertSame('order_settlement', $txn[0]['kind']);

            $entries = db()->table('ledger_entries')->where('ledger_transaction_id', $txn[0]['id'])->countAllResults();
            self::assertSame(10, (int) $entries, 'Two creators × (credit gross, debit fee, platform mirror legs) + the platform mirror set.');

            $audit = db()->table('audit_logs')->where('action', 'finance.order_settlement_recorded')->where('target_id', $txn[0]['id'])->countAllResults();
            self::assertSame(1, (int) $audit, 'The settlement audit row landed through the real audit writer.');
        } finally {
            $factories->setValue(null, $factoriesBefore);
            $shared->setValue(null, $sharedBefore);
            \Config\Services::injectMock('eventDispatcher', $original);
        }
    }

    // ----------------------------------------------------------------
    // Fixture helpers (the SettlementBoundaryTest staging pattern)
    // ----------------------------------------------------------------

    /**
     * @param list<array{0: int, 1: int}> $items [creatorId, total_minor]
     */
    private function stagePaidOrder(string $orderNumber, array $items): int
    {
        $familyOne  = OrderTestDatabase::family('PM6 Wiring Family One ' . $orderNumber);
        $productOne = OrderTestDatabase::product(self::CREATOR_A, $familyOne, 'pm6-wire-one-' . $orderNumber);
        $licenseOne = OrderTestDatabase::licenseOption($productOne, 1);

        $familyTwo  = OrderTestDatabase::family('PM6 Wiring Family Two ' . $orderNumber);
        $productTwo = OrderTestDatabase::product(self::CREATOR_B, $familyTwo, 'pm6-wire-two-' . $orderNumber);
        $licenseTwo = OrderTestDatabase::licenseOption($productTwo, 1);

        $subtotal = array_sum(array_map(static fn (array $item): int => $item[1], $items));

        $orderId = OrderTestDatabase::order(self::BUYER_ID, $orderNumber, [
            'status'         => 'paid',
            'currency'       => 'USD',
            'subtotal_minor' => $subtotal,
            'discount_minor' => 0,
            'fee_minor'      => 0,
            'tax_minor'      => 0,
            'total_minor'    => $subtotal,
            'paid_at'        => '2026-12-30 09:00:00',
        ]);

        foreach ($items as $index => [$creatorId, $itemTotal]) {
            $productId = $creatorId === self::CREATOR_A ? $productOne : $productTwo;
            $licenseId = $creatorId === self::CREATOR_A ? $licenseOne : $licenseTwo;

            OrderTestDatabase::item($orderId, $productId, $creatorId, $licenseId, [
                'unit_price_minor' => $itemTotal,
                'total_minor'      => $itemTotal,
                'fee_minor'        => 0,
                'discount_minor'   => 0,
            ]);
        }

        return $orderId;
    }
}
